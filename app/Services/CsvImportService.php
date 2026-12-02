<?php

namespace App\Services;

use App\Http\Requests\Issues\StoreIssueRequest;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.15 CSV import (5-D7, 5-R17), web and people only: read() keeps the upload in the person's session (never on disk or
 * in a log), preview() checks every row the way create_issue does, import() creates them all through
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
        'story_points' => ['estimate', 'storypoints', 'points'],
        'due_date' => ['due', 'duedate'],
        'start_date' => ['start', 'startdate'],
        'epic' => ['epic'],
        'parent' => ['parent'],
    ];

    private const SESSION = 'import';

    public function __construct(private IssueService $issues, private LabelService $labels, private AuditLogger $audit) {}

    /**
     * Check the upload and keep it in the session for $project, replacing any earlier one.
     *
     * @return array{headers: list<string>, sample: list<list<string>>, rows: int}
     */
    public function read(Project $project, UploadedFile $file): array
    {
        $csv = (string) file_get_contents($file->getRealPath());
        $csv = str_starts_with($csv, "\u{FEFF}") ? substr($csv, 3) : $csv;
        session()->forget(self::SESSION);
        // A NUL byte means UTF-16 (or binary) even when every byte is otherwise valid UTF-8.
        if (! mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw ValidationException::withMessages(['file' => 'Save the file as CSV UTF-8 and upload it again.']);
        }
        [$headers, $rows] = $this->parse($csv);
        session()->put(self::SESSION, ['project' => $project->id, 'name' => Str::limit($file->getClientOriginalName(), 200), 'csv' => $csv]);

        return ['headers' => $headers, 'sample' => array_slice($rows, 0, 5), 'rows' => count($rows)];
    }

    /** The upload waiting for $project (its name, read() result and a mapping suggested by header name), or null. */
    public function pending(Project $project): ?array
    {
        $upload = session(self::SESSION);
        if (($upload['project'] ?? null) !== $project->id) {
            return null;
        }
        [$headers, $rows] = $this->parse($upload['csv']);
        $names = array_map(fn ($h) => preg_replace('/[^a-z0-9]/', '', Str::lower($h)), $headers);
        $mapping = array_map(fn ($suggest) => array_key_first(array_intersect($names, $suggest)), self::FIELDS);

        return ['name' => $upload['name'], 'headers' => $headers, 'sample' => array_slice($rows, 0, 5), 'rows' => count($rows), 'mapping' => $mapping];
    }

    /**
     * Every row as issue input, and every row's errors (1-based, the header row not counted). `labels` are the label names no
     * row's project has yet: import() creates them (5-R17), so they are not errors here.
     *
     * @return array{items: list<array>, errors: list<array{row: int, message: string}>, labels: list<string>}
     */
    public function preview(Project $project, User $actor, array $mapping): array
    {
        [$headers, $rows] = $this->parse($this->upload($project)['csv']);
        foreach ($mapping as $field => $column) {
            if ($column !== null && $column >= count($headers)) {
                throw ValidationException::withMessages(["mapping.{$field}" => 'Column '.($column + 1)." isn't in the file; it has ".count($headers).' columns.']);
            }
        }

        $rules = new StoreIssueRequest;
        $known = $project->labels()->pluck('name')->mapWithKeys(fn ($n) => [Str::lower($n) => true]);
        $items = $errors = $new = [];
        foreach ($rows as $i => $row) {
            $item = $items[] = $this->item($row, $mapping);
            $isNew = fn ($l) => ! $known->has(Str::lower($l));
            try {
                Validator::make($item, $rules->rules(), $rules->messages())->validate();
                $this->issues->check($project, isset($item['labels']) ? [...$item, 'labels' => array_values(array_filter($item['labels'], fn ($l) => ! $isNew($l)))] : $item);
                foreach (array_filter($item['labels'] ?? [], $isNew) as $label) {
                    $new[Str::lower($label)] ??= $label;
                }
            } catch (ValidationException $e) {
                foreach (collect($e->errors())->flatten() as $message) {
                    $errors[] = ['row' => $i + 1, 'message' => $message];
                }
            }
        }

        return ['items' => $items, 'errors' => $errors, 'labels' => array_values($new)];
    }

    /**
     * 5-D7: all rows or none. shortcut: one transaction holds the project's rank lock for the import (seconds at 1,000 rows),
     * queue it when imports grow.
     */
    public function import(Project $project, User $actor, array $mapping): int
    {
        $name = $this->upload($project)['name'];
        $preview = $this->preview($project, $actor, $mapping);
        if ($errors = $preview['errors']) {
            $rows = count(array_unique(array_column($errors, 'row')));
            throw ValidationException::withMessages(['rows' => ($rows === 1 ? '1 row has' : "{$rows} rows have")." errors, so nothing was imported. Row {$errors[0]['row']}: {$errors[0]['message']}"]);
        }

        $count = DB::transaction(function () use ($project, $actor, $preview, $name) {
            // The project row before the label inserts (which share-lock it), as create() takes it next.
            Project::whereKey($project->id)->lockForUpdate()->first();
            foreach ($preview['labels'] as $label) {
                $this->labels->create($project, ['name' => $label]);
            }
            $count = $this->issues->createMany($project, $actor, $preview['items'])->count();
            $this->audit->log('issues.imported', $project, ['count' => $count, 'file' => $name], actor: $actor);

            return $count;
        });
        session()->forget(self::SESSION);

        return $count;
    }

    /** @return array{project: int, name: string, csv: string} */
    private function upload(Project $project): array
    {
        $upload = session(self::SESSION);
        if (($upload['project'] ?? null) !== $project->id) {
            throw ValidationException::withMessages(['file' => 'Upload a CSV file first.']);
        }

        return $upload;
    }

    /**
     * The header (trimmed) and the rows under it, blank lines skipped. shortcut: comma-separated only, add delimiter
     * detection if people upload semicolon CSVs from Excel locales.
     *
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function parse(string $csv): array
    {
        $max = (int) config('pm.import_rows');
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $headers = null;
        $rows = [];
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $row = array_map(fn ($cell) => (string) $cell, $row);
            if ($headers === null) {
                $headers = array_map('trim', $row);
            } elseif (count($rows) === $max) {
                fclose($handle);
                throw ValidationException::withMessages(['file' => 'The file has more than '.number_format($max).' rows. Split it and import each part.']);
            } else {
                $rows[] = $row;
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

        return [$headers, $rows];
    }

    /** One row as issue input: mapped, non-empty cells only (so defaults apply); type and priority lower-cased; labels split on , or ;. */
    private function item(array $row, array $mapping): array
    {
        $item = [];
        foreach (array_filter($mapping, fn ($column) => $column !== null) as $field => $column) {
            $value = trim($row[$column] ?? '');
            if ($value !== '') {
                $item[$field] = match ($field) {
                    'labels' => array_values(array_filter(array_map('trim', preg_split('/[,;]/', $value)), fn ($l) => $l !== '')),
                    'type', 'priority' => Str::lower($value),
                    default => $value,
                };
            }
        }

        return $item;
    }
}
