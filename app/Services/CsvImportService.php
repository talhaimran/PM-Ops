<?php

namespace App\Services;

use App\Enums\FieldType;
use App\Http\Requests\Issues\StoreIssueRequest;
use App\Models\CustomField;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ProjectPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Spec 7.15 CSV import (5-D7, 5-R17), web and people only: read() keeps the upload in the cache for 30 minutes, per person
 * and project (owner-approved change to 5-R17: not the session, which the database driver rewrites on every request; never
 * on disk or in a log), preview() checks every row the way create_issue does, import() creates them all through
 * IssueService::createMany in one transaction, or nothing. The reporter is always the importer; keys are assigned.
 */
class CsvImportService
{
    /** Mappable fields, in the issue input shape => header names that suggest them (lower case, letters and digits only). */
    public const FIELDS = [
        'title' => ['title', 'summary'],
        'description' => ['description'],
        'type' => ['type', 'issuetype'],
        'status' => ['status'],
        'priority' => ['priority'],
        'assignee' => ['assignee', 'assigneeemail'],
        'group' => ['team', 'group'],
        'labels' => ['labels', 'label'],
        'fix_versions' => ['fixversions', 'fixversion'],
        'affects_versions' => ['affectsversions', 'affectsversion'],
        // 10-R2: Estimate is in the project's unit; Story points still read.
        'estimate' => ['estimate'],
        'story_points' => ['storypoints', 'points'],
        'due_date' => ['due', 'duedate'],
        'start_date' => ['start', 'startdate'],
        // 9-D2: read as Parent (a level 1 key only).
        'epic' => ['epic'],
        'parent' => ['parent'],
    ];

    /** Columns one file may have: the mapping page lists each in 13 selects. */
    private const MAX_COLUMNS = 100;

    public function __construct(private IssueService $issues, private LabelService $labels, private AuditLogger $audit, private CustomFieldService $fields) {}

    /**
     * Check the upload and keep it for $user and $project, replacing any earlier one.
     *
     * @return array{headers: list<string>, sample: list<list<string>>, rows: int}
     */
    public function read(Project $project, User $user, UploadedFile $file): array
    {
        $csv = (string) file_get_contents($file->getRealPath());
        $csv = str_starts_with($csv, "\u{FEFF}") ? substr($csv, 3) : $csv;
        Cache::forget($this->key($project, $user));
        // A NUL byte means UTF-16 (or binary) even when every byte is otherwise valid UTF-8.
        if (! mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw ValidationException::withMessages(['file' => 'Save the file as CSV UTF-8 and upload it again.']);
        }
        $delimiter = $this->delimiter($csv);
        [$headers, $rows] = $this->parse($csv, $delimiter);
        // `id` binds a preview to this upload: Import refuses another file (one uploaded after the preview, in another tab).
        Cache::put($this->key($project, $user), ['id' => hash('sha256', $csv), 'name' => Str::limit($file->getClientOriginalName(), 200), 'rows' => count($rows), 'delimiter' => $delimiter, 'csv' => $csv], now()->addMinutes(30));

        return ['headers' => $headers, 'sample' => array_slice($rows, 0, 5), 'rows' => count($rows)];
    }

    /** The upload waiting for $project (its name, read() result and a mapping suggested by header name), or null. */
    public function pending(Project $project, User $user): ?array
    {
        if (! $upload = Cache::get($this->key($project, $user))) {
            return null;
        }
        [$headers, $rows] = $this->parse($upload['csv'], $upload['delimiter']);
        $names = array_map($this->plain(...), $headers);
        $mapping = array_map(fn ($suggest) => array_key_first(array_intersect($names, $suggest)), self::FIELDS);
        // 10-R2: with an Estimate column (our own export has Estimate and Story points) only it is suggested, or a points project
        // refuses every row ("Send estimate only."); a person can still map Story points by hand.
        if ($mapping['estimate'] !== null) {
            $mapping['story_points'] = null;
        }
        // 11-R17: any live field, listed after the built-ins; a header named like a field (or its key) suggests it, unless a built-in took the column.
        $fields = $project->workspace->customFields()->live()->orderBy('name')->get(['key', 'name']);
        foreach ($fields as $field) {
            $column = array_key_first(array_diff_key(array_intersect($names, [$this->plain($field->name), $this->plain($field->key)]), array_flip(array_filter($mapping, fn ($c) => $c !== null))));
            $column !== null && $mapping["field:{$field->key}"] = $column;
        }

        return ['name' => $upload['name'], 'headers' => $headers, 'sample' => array_slice($rows, 0, 5), 'rows' => count($rows), 'delimiter' => $upload['delimiter'], 'mapping' => $mapping,
            'fields' => $fields->map(fn ($f) => ['key' => $f->key, 'name' => $f->name])->all()];
    }

    /**
     * Every row as issue input, and every row's errors (`row` is the spreadsheet row, the header being row 1), `numbers` each item's row. `labels` are the label names the
     * project doesn't have yet: import() creates them (5-R17), at most `pm.import_new_labels`. `upload` is the upload's id.
     *
     * @return array{items: list<array>, numbers: list<int>, errors: list<array{row: int, message: string}>, labels: list<string>, upload: string}
     */
    public function preview(Project $project, User $user, array $mapping): array
    {
        return $this->check($project, $user, $this->upload($project, $user), $mapping);
    }

    /** preview() for an upload already read, so import() reads the cache once. */
    private function check(Project $project, User $user, array $upload, array $mapping): array
    {
        [$headers, $rows, $numbers] = $this->parse($upload['csv'], $upload['delimiter']);
        $used = [];
        foreach ($mapping as $field => $column) {
            if ($column !== null && $column >= count($headers)) {
                throw ValidationException::withMessages(["mapping.{$field}" => 'Column '.($column + 1)." isn't in the file; it has ".count($headers).' columns.']);
            }
            if ($column !== null) {
                isset($used[$column]) && throw ValidationException::withMessages(["mapping.{$field}" => 'Column '.($column + 1).' is mapped twice.']);
                $used[$column] = true;
            }
        }

        $rules = new StoreIssueRequest;
        $known = $project->labels()->pluck('name')->mapWithKeys(fn ($n) => [Str::lower($n) => true]);
        $fields = $this->mappedFields($project, $mapping);
        $items = $errors = $new = [];
        // Field definitions are read once for all rows (FieldValueService::batch).
        $this->issues->batch(function () use ($project, $user, $rows, $numbers, $mapping, $fields, $rules, $known, &$items, &$errors, &$new) {
            $this->checkRows($project, $user, $rows, $numbers, $mapping, $fields, $rules, $known, $items, $errors, $new);
        });

        if (count($new) > ($cap = (int) config('pm.import_new_labels'))) {
            throw ValidationException::withMessages(['mapping.labels' => 'The file has '.count($new)." labels {$project->key} doesn't have yet; an import creates at most {$cap}. Create them first, or map Labels to another column."]);
        }

        return ['items' => $items, 'numbers' => $numbers, 'errors' => $errors, 'labels' => array_values($new), 'upload' => $upload['id']];
    }

    private function checkRows(Project $project, User $user, array $rows, array $numbers, array $mapping, array $fields, StoreIssueRequest $rules, $known, array &$items, array &$errors, array &$new): void
    {
        foreach ($rows as $i => $row) {
            $item = $items[] = $this->item($row, $mapping, $fields);
            $isNew = fn ($l) => ! $known->has(Str::lower($l));
            try {
                Validator::make($item, $rules->rules(), $rules->messages())->validate();
                $this->issues->check($project, $user, isset($item['labels']) ? [...$item, 'labels' => array_values(array_filter($item['labels'], fn ($l) => ! $isNew($l)))] : $item);
                foreach (array_filter($item['labels'] ?? [], $isNew) as $label) {
                    $new[Str::lower($label)] ??= $label;
                }
            } catch (ValidationException $e) {
                foreach (collect($e->errors())->flatten() as $message) {
                    $errors[] = ['row' => $numbers[$i], 'message' => $message];
                }
            }
        }
    }

    /**
     * 5-D7: all rows or none. shortcut: one transaction holds the project's rank lock for the import (seconds at 1,000 rows),
     * queue it when imports grow.
     */
    public function import(Project $project, User $actor, array $mapping, string $previewed): int
    {
        $upload = $this->upload($project, $actor);
        if (! hash_equals($upload['id'], $previewed)) {
            throw ValidationException::withMessages(['file' => 'The file changed since the preview. Preview it again.']);
        }
        $name = $upload['name'];
        $preview = $this->check($project, $actor, $upload, $mapping);
        if ($errors = $preview['errors']) {
            throw $this->refused(count(array_unique(array_column($errors, 'row'))), $errors[0]['row'], $errors[0]['message']);
        }

        $count = DB::transaction(function () use ($project, $actor, $preview, $name) {
            // The project row before the label inserts (which share-lock it), as create() takes it next.
            ProjectPolicy::ensureWritable(Project::whereKey($project->id)->lockForUpdate()->firstOrFail());
            // The audit row below share-locks the workspace row (FK): taken now, before create() share-locks type and field
            // rows, so a settings write (workspace row, then type and field rows) can't close a cycle with it.
            Workspace::whereKey($project->workspace_id)->sharedLock()->first();
            // What changed since the re-check above (a label made meanwhile, a status removed) is named by its row too.
            foreach ($preview['labels'] as $label) {
                try {
                    $this->labels->create($project, ['name' => $label]);
                } catch (ValidationException $e) {
                    $row = collect($preview['items'])->search(fn ($item) => in_array(Str::lower($label), array_map(Str::lower(...), $item['labels'] ?? []), true));
                    throw $this->refused(1, $preview['numbers'][$row], collect($e->errors())->flatten()->first());
                }
            }
            try {
                // shortcut: createMany notifies per row, so a description naming @qa or an email notifies once per row (mention rows are kept);
                // add a no-notify option to create() if imports with many mentions appear.
                $count = $this->issues->batch(fn () => $this->issues->createMany($project, $actor, $preview['items']))->count();
            } catch (ValidationException $e) {
                $key = array_key_first($e->errors());
                $row = (int) explode('.', $key)[1];
                throw $this->refused(1, $preview['numbers'][$row], preg_replace('/^\[issues\.\d+\] /', '', $e->errors()[$key][0]));
            }
            $this->audit->log('issues.imported', $project, ['count' => $count, 'file' => $name], actor: $actor);

            return $count;
        });
        Cache::forget($this->key($project, $actor));

        return $count;
    }

    private function refused(int $rows, int $row, string $message): ValidationException
    {
        return ValidationException::withMessages(['rows' => ($rows === 1 ? '1 row has' : "{$rows} rows have")." errors, so nothing was imported. Row {$row}: {$message}"]);
    }

    /** @return array{id: string, name: string, rows: int, delimiter: string, csv: string} */
    private function upload(Project $project, User $user): array
    {
        return Cache::get($this->key($project, $user)) ?? throw ValidationException::withMessages(['file' => 'Upload a CSV file first.']);
    }

    private function key(Project $project, User $user): string
    {
        return "pm:import:{$project->workspace_id}:{$user->id}:{$project->id}";
    }

    /**
     * PR 69: the separator Excel used (comma, or semicolon in many locales, or tab): whichever of the three appears most often in
     * the header row outside double quotes. None, or a tie, is a comma (a one-column file reads the same either way).
     */
    private function delimiter(string $csv): string
    {
        $counts = [',' => 0, ';' => 0, "\t" => 0];
        $quoted = false;
        $header = ltrim($csv, "\u{FEFF}\r\n");
        for ($i = 0, $n = strlen($header); $i < $n; $i++) {
            $c = $header[$i];
            if ($c === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted && ($c === "\n" || $c === "\r")) {
                break;
            } elseif (! $quoted && isset($counts[$c])) {
                $counts[$c]++;
            }
        }
        arsort($counts); // stable: on a tie the comma (listed first) stays first

        return max($counts) > 0 ? array_key_first($counts) : ',';
    }

    /**
     * The header (trimmed) and the rows under it, blank lines skipped, split on $delimiter (from delimiter()). The third item
     * is each row's number as a spreadsheet shows it: the header is row 1, blank lines count, a multi-line cell is one row.
     *
     * @return array{0: list<string>, 1: list<list<string>>, 2: list<int>}
     */
    private function parse(string $csv, string $delimiter): array
    {
        $max = (int) config('pm.import_rows');
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv) === strlen($csv) || throw new RuntimeException('Could not write the CSV to temporary storage.');
        rewind($handle);
        $headers = null;
        $rows = $numbers = [];
        $line = 0;
        while (($row = fgetcsv($handle, separator: $delimiter, escape: '')) !== false) {
            $line++;
            if ($row === [null]) {
                continue;
            }
            $row = array_map(fn ($cell) => (string) $cell, $row);
            if ($headers === null) {
                $headers = array_map('trim', $row);
                if (count($headers) > self::MAX_COLUMNS) {
                    fclose($handle);
                    throw ValidationException::withMessages(['file' => 'The file has '.count($headers).' columns; an import reads at most '.self::MAX_COLUMNS.". Remove the columns you don't need."]);
                }
            } elseif (count($rows) === $max) {
                fclose($handle);
                throw ValidationException::withMessages(['file' => 'The file has more than '.number_format($max).' rows. Split it and import each part.']);
            } else {
                $rows[] = $row;
                $numbers[] = $line;
            }
        }
        fclose($handle);

        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'The file has no rows under its header row.']);
        }
        $seen = [];
        foreach (array_filter($headers, fn ($h) => $h !== '') as $header) {
            if (isset($seen[$key = Str::lower($header)])) {
                throw ValidationException::withMessages(['file' => "The header row has \"{$header}\" twice. Give each column its own name."]);
            }
            $seen[$key] = true;
        }

        return [$headers, $rows, $numbers];
    }

    private function split(string $value, string $pattern): array
    {
        return array_values(array_filter(array_map('trim', preg_split($pattern, $value)), fn ($l) => $l !== ''));
    }

    private function plain(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower($name));
    }

    /**
     * 11-R17: the live fields the `field:{key}` mapping entries name, by that entry, looked up once for the import (a name or
     * key in any case, as input reads it); an unknown or archived one is refused before any row is read.
     *
     * @return array<string, CustomField>
     */
    private function mappedFields(Project $project, array $mapping): array
    {
        $workspace = $project->workspace;
        $fields = $seen = [];
        foreach (array_filter(array_keys($mapping), fn ($f) => str_starts_with($f, 'field:')) as $entry) {
            if ($mapping[$entry] === null) {
                continue;
            }
            $field = $this->fields->resolve($workspace, substr($entry, 6), "mapping.{$entry}");
            $field->archived_at && throw ValidationException::withMessages(["mapping.{$entry}" => "{$field->name} is archived."]);
            isset($seen[$field->id]) && throw ValidationException::withMessages(["mapping.{$entry}" => "{$field->name} is mapped twice."]);
            $seen[$field->id] = true;
            $fields[$entry] = $field;
        }

        return $fields;
    }

    /** One row as issue input: mapped, non-empty cells only (so defaults apply); priority lower-cased (a type is matched by name or key in any case); labels split on , or ;; a field column as `custom_fields` by key (a checkbox No as false, a multi-select split on , only). */
    private function item(array $row, array $mapping, array $fields = []): array
    {
        $item = [];
        foreach (array_filter($mapping, fn ($column) => $column !== null) as $field => $column) {
            $value = trim($row[$column] ?? '');
            if (str_starts_with($field, 'field:')) {
                // Yes / true / 1 tick a checkbox; No / false / 0 send false (named, so the type's default doesn't tick it); anything else is refused as text.
                if ($value !== '') {
                    $item['custom_fields'][$fields[$field]->key] = match ($fields[$field]->type) {
                        // Commas only: an option name can't hold one but may hold ";" (the CSV export joins with ", ").
                        FieldType::MultiSelect => $this->split($value, '/,/'),
                        FieldType::Checkbox => match (true) {
                            in_array(Str::lower($value), ['yes', 'true', '1', 'y', 'x'], true) => true,
                            in_array(Str::lower($value), ['no', 'false', '0', 'n'], true) => false,
                            default => $value,
                        },
                        default => $value,
                    };
                }
            } elseif ($value !== '') {
                $item[$field] = match ($field) {
                    'labels' => $this->split($value, '/[,;]/'),
                    // A version name may contain ";" (not ",").
                    'fix_versions', 'affects_versions' => $this->split($value, '/,/'),
                    'priority' => Str::lower($value),
                    default => $value,
                };
            }
        }

        return $item;
    }
}
