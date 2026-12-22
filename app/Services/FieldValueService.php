<?php

namespace App\Services;

use App\Enums\FieldType;
use App\Models\CustomField;
use App\Models\Issue;
use App\Models\IssueFieldValue;
use App\Models\IssueType;
use App\Models\IssueTypeField;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.6 (11-R1, 11-R10 to 11-R13, 11-R17, 11-R18): custom field values, the only writer of `issue_field_values`, called
 * from IssueService::create/save inside the issue's transaction. Input and output are readable (option names, emails);
 * rows hold option ids, user ids and typed columns. Field rows are share-locked (CustomFieldService::inLockOrder) before a
 * value is written, so an archive, delete or option removal waits for the save, or the save sees it.
 */
class FieldValueService
{
    /** Definitions read once while batch() runs, by workspace: the field rows, the type's bindings and the lookups already made. */
    private ?array $batch = null;

    public function __construct(private CustomFieldService $fields) {}

    /**
     * Runs $fn (a CSV import's rows) reading each workspace's field rows, type bindings and field lookups once, not per issue.
     * Inside a transaction the first read share-locks them until commit, so later rows see the same rows; outside one (the
     * preview) nothing changes meanwhile that the import's own re-check wouldn't catch. Each call starts empty.
     */
    public function batch(\Closure $fn): mixed
    {
        $this->batch = [];
        try {
            return $fn();
        } finally {
            $this->batch = null;
        }
    }

    /**
     * The rows to write per field id (an empty list clears it) from `custom_fields` input: {key or name: value}.
     * On create ($issue null) defaults fill the type's live fields not sent, then an empty required one is refused
     * ($cloneOf names the original a clone copies). A retype ($issue's type isn't $type) also clears every value whose
     * field $type lacks. $restoring (Undo, clone) takes archived fields and fields off the type back, and skips a person
     * no longer in the project.
     *
     * @return array<int, list<array<string, mixed>>>
     */
    public function resolve(Project $project, IssueType $type, array $input, ?Issue $issue, bool $restoring = false, ?string $cloneOf = null): array
    {
        if ($input !== [] && array_is_list($input)) {
            throw ValidationException::withMessages(['custom_fields' => 'custom_fields maps field keys to values, e.g. {"severity": "S1"}.']);
        }
        $retyped = $issue && $issue->issue_type_id !== $type->id;
        // A plain read: binding rows are locked only after the field rows below, the order setFields takes them in.
        if (! $input && ! $retyped && ($issue || ($this->batch === null && IssueTypeField::where('issue_type_id', $type->id)->doesntExist()))) {
            return [];
        }

        $workspace = $project->loadMissing('workspace')->workspace;
        // Every field row of the workspace, share-locked in index order (the lock settings writes wait for), then the
        // type's fields read under that lock, so a setFields committed meanwhile is seen.
        $once = fn (string $part, string|int $key, \Closure $read) => $this->batch === null ? $read() : ($this->batch[$workspace->id][$part][$key] ??= $read());
        $all = $once('all', 0, fn () => $this->fields->inLockOrder($workspace->id)->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->get()->keyBy('id'));
        $bound = $once('bound', $type->id, fn () => IssueTypeField::where('issue_type_id', $type->id)->orderBy('position')->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->get()->keyBy('custom_field_id'));
        $live = $bound->filter(fn (IssueTypeField $b) => ! $all[$b->custom_field_id]->archived_at);
        $keys = fn () => $live->isEmpty() ? "{$type->name} has no custom fields." : "{$type->name}'s fields: ".$live->map(fn ($b) => $all[$b->custom_field_id]->key)->implode(', ').'.';

        $resolved = $named = $sent = [];
        // Matched against the locked rows in one query.
        $found = $once('found', implode("\0", array_keys($input)), fn () => $this->fields->resolveMany($all, array_keys($input), capped: ! $restoring));
        foreach (array_keys($input) as $i => $ref) {
            $value = $input[$ref];
            $key = "custom_fields.{$ref}";
            $field = $found[$i] ?? throw ValidationException::withMessages([$key => "Unknown field \"{$ref}\". {$keys()}"]);
            if (! $restoring && $field->archived_at) {
                throw ValidationException::withMessages([$key => "{$field->name} is archived."]);
            }
            if (! $restoring && ! $bound->has($field->id)) {
                throw ValidationException::withMessages([$key => "{$field->name} isn't a field of {$type->name}. {$keys()}"]);
            }
            isset($named[$field->id]) && throw ValidationException::withMessages(["custom_fields.{$field->key}" => "{$field->name} is named twice."]);
            $named[$field->id] = true;
            $sent[$field->id] = $value;
            $rows = $this->parse($field, $value, $key, $project, $issue, $restoring);
            if ($rows !== null) {
                $resolved[$field->id] = $rows;
            }
        }

        if (! $issue) {
            foreach ($live as $id => $binding) {
                // A field sent empty gets no default.
                if (! isset($named[$id]) && $binding->default !== null) {
                    $resolved[$id] = $this->rows($all[$id], $binding->default);
                }
                if ($binding->required && empty($resolved[$id])) {
                    $field = $all[$id];
                    $options = $field->type->hasOptions() ? ' Options: '.collect($field->options)->pluck('name')->implode(', ').'.' : '';
                    // A clone's person who left: the email sent for this field isn't an active member of the project.
                    $who = $cloneOf && is_string($sent[$id] ?? null) ? User::where('email', strtolower(trim($sent[$id])))->first() : null;
                    $left = $who ? "{$who->name} ({$who->email}) on {$cloneOf} is no longer a member of {$project->key}, so {$field->name} can't be copied. Change {$field->name} on {$cloneOf} to a current member, then clone it." : null;
                    throw ValidationException::withMessages(["custom_fields.{$field->key}" => $cloneOf
                        ? ($left ?? "Set {$field->name} on {$cloneOf} first, then clone it.")
                        : "{$field->name} is required for {$type->name}.{$options}"]);
                }
            }
        }
        if ($retyped) {
            // 11-R12: the issue row is locked, so its values can't change under this read.
            foreach (IssueFieldValue::where('issue_id', $issue->id)->whereNotIn('custom_field_id', $bound->keys())->distinct()->pluck('custom_field_id') as $id) {
                $resolved[$id] ??= [];
            }
        }

        return $resolved;
    }

    /** Replaces the values of each field in $resolved (resolve()'s result) on $issue; the caller holds the issue row. */
    public function write(Issue $issue, array $resolved): void
    {
        if (! $resolved) {
            return;
        }
        IssueFieldValue::where('issue_id', $issue->id)->whereIn('custom_field_id', array_keys($resolved))->delete();
        $rows = [];
        foreach ($resolved as $fieldId => $values) {
            foreach (array_values($values) as $seq => $value) {
                $rows[] = ['issue_id' => $issue->id, 'custom_field_id' => $fieldId, 'seq' => $seq, 'value_text' => null, 'value_number' => null, 'value_date' => null, 'value_user_id' => null, ...$value];
            }
        }
        $rows && IssueFieldValue::insert($rows);
        $issue->unsetRelation('fieldValues');
    }

    /** 11-R12: the confirm's sentence for a retype of $issue to $to, or null when it removes nothing. */
    public function retypeQuestion(Issue $issue, IssueType $to): ?string
    {
        $parts = $this->droppedFields($issue, $to)->map(fn ($d) => "{$d[0]->name} (".Str::limit($d[1], 60).')');

        return $parts->isEmpty() ? null : "Changing {$issue->key} to {$to->name} removes ".($parts->count() > 1 ? $parts->slice(0, -1)->implode(', ').' and '.$parts->last() : $parts[0]).'.';
    }

    /**
     * 11-R13: every value on $issue as the activity log shows it, `field:{key}` => text (option names, emails, dates).
     *
     * @return array<string, string>
     */
    public function readable(Issue $issue): array
    {
        return IssueFieldValue::where('issue_id', $issue->id)->with(['field', 'user:id,email'])->orderBy('custom_field_id')->orderBy('seq')->get()
            ->groupBy('custom_field_id')->mapWithKeys(fn (Collection $rows) => ['field:'.$rows[0]->field->key => $this->text($rows[0]->field, $rows)])->all();
    }

    /**
     * Loads the values (with fields and people) and the types' fields of $issues that lack them: a fixed number of queries.
     * With $fieldIds only those fields' values load (a list that shows some columns, the board's card fields); null = all.
     *
     * @param  list<int>|null  $fieldIds
     */
    public function loadFor(iterable $issues, ?array $fieldIds = null): void
    {
        $issues = collect($issues)->filter(fn ($i) => $i instanceof Issue && ! $i->relationLoaded('fieldValues'))->values();
        if ($issues->isNotEmpty()) {
            EloquentCollection::make($issues->all())->load([
                'fieldValues' => fn ($q) => $fieldIds === null ? $q : $q->whereIn('custom_field_id', $fieldIds),
                'fieldValues.field', 'fieldValues.user:id,name,email',
            ])->loadMissing('issueType.fields');
            $issues->each(fn (Issue $i) => $i->partialValues = $fieldIds !== null);
        }
    }

    /** For readers that need every value: drops a filtered load (lists, the board) and loads them all. */
    private function loadAll(Issue $issue): void
    {
        if ($issue->partialValues) {
            $issue->unsetRelation('fieldValues')->partialValues = false;
        }
        $this->loadFor([$issue]);
    }

    /**
     * 11-R10: the live fields on $issue's type that have a value, in type order, by key: option names, numbers, dates, true,
     * text; a person as {name, email} (or {name} for webhooks, 7-D1). Every value, reloading a filtered loadFor(); $asLoaded
     * is for lists and boards, which show only what they loaded.
     *
     * @return array<string, mixed>
     */
    public function present(Issue $issue, string $users = 'email', bool $asLoaded = false): array
    {
        $asLoaded ? $this->loadFor([$issue]) : $this->loadAll($issue);
        $issue->loadMissing('issueType.fields');
        $values = $issue->fieldValues->groupBy('custom_field_id');
        $out = [];
        foreach ($issue->issueType->fields as $binding) {
            $rows = $values->get($binding->custom_field_id);
            if ($rows && ! $rows[0]->field->archived_at) {
                $field = $rows[0]->field;
                $out[$field->key] = $field->type === FieldType::User
                    ? ['name' => $rows[0]->user?->name, ...($users === 'email' ? ['email' => $rows[0]->user?->email] : [])]
                    : $this->value($field, $rows);
            }
        }

        return $out;
    }

    /**
     * 11-R15: the field columns `columns=key,key` names (keys, any case), live fields of $workspaceId in that order; an
     * unknown or archived key is left out, so an old link still opens. IssueListRequest caps them at 8.
     *
     * @return Collection<int, CustomField>
     */
    public function columns(int $workspaceId, ?string $keys): Collection
    {
        $keys = collect(explode(',', (string) $keys))->map(fn ($k) => strtolower(trim($k)))->filter()->unique()->values();
        $fields = $keys->isEmpty() ? collect() : CustomField::where('workspace_id', $workspaceId)->live()->whereIn('key', $keys)->get()->keyBy('key');

        return $keys->map(fn ($k) => $fields->get($k))->filter()->values();
    }

    /**
     * 11-R17: every value $issue holds as the project export writes it, by key: archived fields and fields its type lacks too,
     * option names, a person's email. A number is a JSON number: json_encode prints the shortest float that reads back as the
     * stored value, exact within the 15-digit rule. Call loadFor() on a batch first.
     *
     * @return array<string, mixed>
     */
    public function all(Issue $issue): array
    {
        $this->loadAll($issue);

        return $issue->fieldValues->sortBy('custom_field_id')->groupBy('custom_field_id')->mapWithKeys(fn (Collection $rows) => [
            $rows[0]->field->key => $this->value($rows[0]->field, $rows, input: true),
        ])->all();
    }

    /** 11-R15: the CSV cells of $fields (columns()) for $issue: option names, a person's name, Yes, as text; null when empty. */
    public function cells(Issue $issue, Collection $fields): array
    {
        $values = $this->present($issue, asLoaded: true);

        return $fields->map(fn (CustomField $f) => match (true) {
            ! array_key_exists($f->key, $values) => null,
            $f->type === FieldType::User => $values[$f->key]['name'],
            $f->type === FieldType::MultiSelect => implode(', ', $values[$f->key]),
            $f->type === FieldType::Checkbox => 'Yes',
            // The stored decimal, not present()'s float: PHP prints floats to 14 digits and numbers take 15.
            $f->type === FieldType::Number => self::number($issue->fieldValues->firstWhere('custom_field_id', $f->id)->value_number),
            default => (string) $values[$f->key],
        })->all();
    }

    /**
     * 11-R15: the board card's fields: its type's on_card fields that have a value (live), at most 3, in type order, each
     * {key, name, type, value} with the value as present() gives it. Call loadFor() on the board's issues first.
     *
     * @return list<array{key: string, name: string, type: string, value: mixed}>
     */
    public function cardFields(Issue $issue): array
    {
        $values = $this->present($issue, asLoaded: true);
        $byId = $issue->fieldValues->keyBy('custom_field_id');

        return $issue->issueType->fields->where('on_card', true)->map(fn ($b) => $byId->get($b->custom_field_id)?->field)
            ->filter(fn ($f) => $f && array_key_exists($f->key, $values))->take(3)
            ->map(fn (CustomField $f) => ['key' => $f->key, 'name' => $f->name, 'type' => $f->type->value, 'value' => $values[$f->key]])->values()->all();
    }

    /**
     * $issue's values in the input shape (option names, emails), so they can be sent back: every value (Undo), plus null for
     * each of $refs it lacks; or with $onType only the live fields of its type, null when empty (clone, 11-R17).
     *
     * @param  list<string>  $refs  keys or names the caller sent
     * @return array<string, mixed>
     */
    public function input(Issue $issue, bool $onType = false, array $refs = []): array
    {
        $this->loadAll($issue);
        $values = $issue->fieldValues->groupBy('custom_field_id');
        $out = [];
        if ($onType) {
            foreach ($issue->loadMissing('issueType.fields.field')->issueType->fields as $binding) {
                if (! $binding->field->archived_at) {
                    $rows = $values->get($binding->custom_field_id);
                    $out[$binding->field->key] = $rows ? $this->value($binding->field, $rows, input: true) : null;
                }
            }

            return $out;
        }
        foreach ($values as $rows) {
            $out[$rows[0]->field->key] = $this->value($rows[0]->field, $rows, input: true);
        }
        $workspace = $issue->loadMissing('project.workspace')->project->workspace;
        // An unknown ref is left out: the edit itself is refused.
        foreach (array_filter($this->fields->resolveMany($workspace->customFields()->get(), $refs, capped: false)) as $field) {
            $out[$field->key] ??= null;
        }

        return $out;
    }

    /**
     * 11-R18: $type's live fields in order as a JSON Schema object: title = name, description = help, enum = option names,
     * format date/uri/email, default, required = required on create.
     *
     * @return array<string, mixed>
     */
    public function schema(IssueType $type): array
    {
        $properties = $required = [];
        foreach ($type->fields()->with('field')->get()->reject(fn ($b) => $b->field->archived_at) as $binding) {
            $field = $binding->field;
            $names = collect($field->options ?? [])->pluck('name')->all();
            // CR7: the number rule rides in the description, where a client reads it ($comment is dropped by most).
            $description = trim($field->help.($field->type === FieldType::Number ? ' '.ucfirst(FieldType::NUMBER_RULE).'.' : ''));
            $properties[$field->key] = [
                'title' => $field->name,
                ...($description !== '' ? ['description' => $description] : []),
                ...match ($field->type) {
                    FieldType::ShortText => ['type' => 'string', 'maxLength' => FieldType::SHORT_MAX],
                    FieldType::LongText => ['type' => 'string', 'maxLength' => FieldType::LONG_MAX],
                    FieldType::Number => ['type' => 'number', 'minimum' => -FieldType::NUMBER_MAX, 'maximum' => FieldType::NUMBER_MAX,
                        'multipleOf' => 10 ** -FieldType::NUMBER_DECIMALS],
                    FieldType::Date => ['type' => 'string', 'format' => 'date'],
                    FieldType::Select => ['type' => 'string', 'enum' => $names],
                    FieldType::MultiSelect => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $names], 'maxItems' => FieldType::MULTI_MAX, 'uniqueItems' => true],
                    FieldType::User => ['type' => 'string', 'format' => 'email'],
                    FieldType::Checkbox => ['type' => 'boolean'],
                    FieldType::Url => ['type' => 'string', 'format' => 'uri', 'maxLength' => FieldType::URL_MAX],
                },
                ...($binding->default !== null ? ['default' => $this->defaultOut($field, $binding->default)] : []),
            ];
            $binding->required && $required[] = $field->key;
        }

        return ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false];
    }

    /** @return Collection<int, array{0: CustomField, 1: string}> the values a retype to $to removes, by field id */
    private function droppedFields(Issue $issue, IssueType $to): Collection
    {
        $bound = IssueTypeField::where('issue_type_id', $to->id)->pluck('custom_field_id');

        return IssueFieldValue::where('issue_id', $issue->id)->whereNotIn('custom_field_id', $bound)->with(['field', 'user:id,email'])->orderBy('custom_field_id')->orderBy('seq')->get()
            ->groupBy('custom_field_id')->map(fn (Collection $rows) => [$rows[0]->field, $this->text($rows[0]->field, $rows)])->values();
    }

    /** One value from input as rows; [] clears; null skips it (a person who left the project, on restore). */
    private function parse(CustomField $field, mixed $value, string $key, Project $project, ?Issue $issue, bool $restoring): ?array
    {
        if ($value === null || $value === [] || $value === false || (is_string($value) && trim($value) === '')) {
            return [];
        }
        $fail = fn (string $message) => throw ValidationException::withMessages([$key => $message]);

        return match ($field->type) {
            // The kinds a type default takes share its parsing (CustomFieldService::defaultValue).
            FieldType::Select, FieldType::MultiSelect, FieldType::Checkbox, FieldType::ShortText => $this->rows($field, $this->fields->defaultValue($field, $value, $key)),
            // Stored as the normal string (no float on the way); one that breaks the rule gets defaultValue's refusal.
            FieldType::Number => [['value_number' => CustomFieldService::number($value) ?? $this->fields->defaultValue($field, $value, $key)]],
            FieldType::LongText => match (true) {
                ! is_string($value) || mb_strlen($value) > FieldType::LONG_MAX => $fail("{$field->name} takes Markdown text up to ".number_format(FieldType::LONG_MAX).' characters.'),
                // value_text is TEXT (65,535 bytes): 20,000 characters of emoji don't fit.
                strlen($value) > 65535 => $fail("{$field->name} is too long. Keep it under ".number_format(FieldType::LONG_MAX).' characters (fewer with emoji).'),
                default => [['value_text' => $value]],
            },
            FieldType::Date => is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                ? [['value_date' => $value]] : $fail("{$field->name} takes a date like 2027-01-31."),
            FieldType::Url => [['value_text' => $this->url($field, $value, $fail)]],
            FieldType::User => ($id = $this->userId($field, $value, $fail, $project, $issue, $restoring)) ? [['value_user_id' => $id]] : null,
        };
    }

    /** 11-R1: http or https only, at most FieldType::URL_MAX characters; anything else (javascript:, data:, spaces) is refused. */
    private function url(CustomField $field, mixed $value, \Closure $fail): string
    {
        $url = is_string($value) ? trim($value) : '';
        mb_strlen($url) > FieldType::URL_MAX && $fail("{$field->name} takes a link up to ".number_format(FieldType::URL_MAX).' characters.');
        // Scheme and host by regex: parse_url mangles some UTF-8 bytes (0x80-0x9F) in some locales. The check sees the host as punycode; the value is kept as typed.
        preg_match('~^([a-z][a-z0-9+.-]*)://([^/?#@]*@)?([^/?#:]+)~i', $url, $m);
        $scheme = strtolower($m[1] ?? '');
        $ascii = isset($m[3]) && ($converted = idn_to_ascii($m[3])) ? $m[1].'://'.($m[2] ?? '').$converted.substr($url, strlen($m[0])) : $url;
        if (! in_array($scheme, ['http', 'https'], true) || preg_match('/\s/', $url) || filter_var($ascii, FILTER_VALIDATE_URL) === false) {
            $fail('Links must start with http:// or https://.');
        }

        return $url;
    }

    /**
     * 11-R1: an active member of the project, by email (an agent has none). The person already in this field re-sent
     * unchanged still resolves (as an assignee does, 5-R14); on restore any member does, and someone who left is skipped.
     */
    private function userId(CustomField $field, mixed $value, \Closure $fail, Project $project, ?Issue $issue, bool $restoring): ?int
    {
        is_string($value) || $fail("{$field->name} takes a person's email.");
        $email = strtolower(trim($value));
        if ($id = $project->activeMembers()->where('email', $email)->value('users.id')) {
            return $id;
        }
        $member = $project->members()->where('email', $email)->value('users.id');
        $current = fn () => $issue && IssueFieldValue::where('issue_id', $issue->id)->where('custom_field_id', $field->id)->value('value_user_id') === $member;
        if ($member && ($restoring || $current())) {
            return $member;
        }
        if ($restoring) {
            // A clone skips someone who left (a deactivated person is still a member, so it copies them); resolve() names them if the field is required.
            return null;
        }
        $why = $member ? "is deactivated in {$project->loadMissing('workspace')->workspace->name}" : "is not a member of {$project->key}";

        return $fail(trim($value)." {$why}. {$field->name} takes one of: ".$project->activeMembers()->orderBy('email')->limit(50)->pluck('email')->implode(', ').'.');
    }

    /** A stored value (option id or ids, true, a number or text; as defaults hold them) as rows. */
    private function rows(CustomField $field, mixed $stored): array
    {
        return match ($field->type) {
            FieldType::MultiSelect => array_map(fn ($id) => ['value_number' => $id], (array) $stored),
            FieldType::Select => [['value_number' => $stored]],
            // A default is a JSON number: its shortest form is exact within the digit rule (a string cast could round it).
            FieldType::Number => [['value_number' => CustomFieldService::number($stored)]],
            FieldType::Checkbox => [['value_number' => 1]],
            default => [['value_text' => $stored]],
        };
    }

    /** A field's rows as output (or, with $input, as input: a person by email). */
    private function value(CustomField $field, Collection $rows, bool $input = false): mixed
    {
        $option = fn ($row) => collect($field->options)->firstWhere('id', (int) $row->value_number)['name'] ?? null;

        return match ($field->type) {
            FieldType::Select => $option($rows[0]),
            FieldType::MultiSelect => $rows->map($option)->filter()->values()->all(),
            FieldType::Number => str_contains($n = self::number($rows[0]->value_number), '.') ? (float) $n : (int) $n,
            FieldType::Date => $rows[0]->value_date?->format('Y-m-d'),
            FieldType::Checkbox => true,
            FieldType::User => $input ? $rows[0]->user?->email : $rows[0]->user?->name,
            default => $rows[0]->value_text,
        };
    }

    /** As the activity log shows it. */
    private function text(CustomField $field, Collection $rows): string
    {
        return match ($field->type) {
            FieldType::MultiSelect => implode(', ', $this->value($field, $rows)),
            FieldType::Checkbox => 'Yes',
            FieldType::User => (string) $rows[0]->user?->email,
            // The normal string, never a float cast (PHP's precision setting rounds those), so a change always shows.
            FieldType::Number => self::number($rows[0]->value_number),
            default => (string) $this->value($field, $rows),
        };
    }

    /**
     * 11-R20: what the forms, the issue view and the settings editor draw, by type id: the type's name and template and its
     * live fields in order (options and defaults as names, as input reads them). Definitions only, never values: one query.
     *
     * @return array<int, array{name: string, template: ?string, fields: list<array<string, mixed>>}>
     */
    public function definitions(Workspace $workspace): array
    {
        // One query (eager loads cost three): types left-joined to their live fields (a type with none still appears); rows are
        // plain objects, so the field is built as a model only to reuse its type and options casts.
        $rows = DB::table('issue_types as t')->where('t.workspace_id', $workspace->id)
            ->leftJoin('issue_type_fields as b', 'b.issue_type_id', '=', 't.id')
            ->leftJoin('custom_fields as f', fn ($j) => $j->on('f.id', '=', 'b.custom_field_id')->whereNull('f.archived_at'))
            ->orderBy('t.id')->orderBy('b.position')
            ->get(['t.id as type_id', 't.name as type_name', 't.description_template', 'b.required', 'b.default', 'b.on_card',
                'f.id as field_id', 'f.key', 'f.name', 'f.type', 'f.help', 'f.options', 'f.catalog']);

        return $rows->groupBy('type_id')->map(fn ($group) => [
            'name' => $group[0]->type_name, 'template' => $group[0]->description_template,
            'fields' => $group->filter(fn ($r) => $r->field_id !== null)->map(function ($r) {
                $field = (new CustomField)->newFromBuilder(['id' => $r->field_id, 'key' => $r->key, 'name' => $r->name, 'type' => $r->type, 'help' => $r->help, 'options' => $r->options, 'catalog' => $r->catalog]);
                $default = $r->default === null ? null : json_decode($r->default, true);

                return [
                    'key' => $field->key, 'name' => $field->name, 'type' => $field->type->value, 'help' => $field->help,
                    'options' => collect($field->options)->pluck('name')->all(), 'catalog' => $field->catalog,
                    'fits_on_card' => $field->type->fitsOnCard(), 'takes_default' => $field->type->takesDefault(),
                    'required' => (bool) $r->required, 'default' => $default === null ? null : $this->defaultOut($field, $default), 'on_card' => (bool) $r->on_card,
                ];
            })->values()->all(),
        ])->all();
    }

    /**
     * 11-R9: live issues of each type holding a value of each field, over the projects $viewer can see (never a hidden one's).
     *
     * @return array<int, array<int, int>> type id => field id => issues
     */
    public function valueCounts(Workspace $workspace, User $viewer): array
    {
        $rows = DB::table('issue_field_values')->join('issues', 'issues.id', '=', 'issue_field_values.issue_id')->whereNull('issues.deleted_at')
            ->whereIn('issues.project_id', $viewer->accessibleProjects()->select('projects.id')->getQuery())
            ->whereIn('issues.issue_type_id', $workspace->issueTypes()->select('id')->getQuery())
            ->groupBy('issues.issue_type_id', 'issue_field_values.custom_field_id')
            ->selectRaw('issues.issue_type_id as t, issue_field_values.custom_field_id as f, count(distinct issues.id) as n')->get();

        return $rows->groupBy('t')->map(fn ($r) => $r->pluck('n', 'f')->map(fn ($n) => (int) $n)->all())->all();
    }

    /** A type default (option ids) as input reads it (option names). */
    private function defaultOut(CustomField $field, mixed $default): mixed
    {
        $name = fn ($id) => collect($field->options)->firstWhere('id', $id)['name'] ?? null;

        return match ($field->type) {
            FieldType::Select => $name($default),
            FieldType::MultiSelect => array_values(array_filter(array_map($name, (array) $default))),
            // A number default is stored as its normal string (CustomFieldService::defaultValue); older rows hold a number.
            FieldType::Number => is_string($default) ? json_decode($default) : $default,
            default => $default,
        };
    }

    /** A stored decimal(20,4) ("8.5000") in normal form ("8.5"); a row from before the digit rule keeps its digits. */
    private static function number(string $stored): string
    {
        return CustomFieldService::number($stored) ?? (str_contains($stored, '.') ? rtrim(rtrim($stored, '0'), '.') : $stored);
    }
}
