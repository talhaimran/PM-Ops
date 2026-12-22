<?php

namespace App\Services;

use App\Console\Commands\PurgeDeletedIssues;
use App\Enums\Entitlement;
use App\Enums\FieldType;
use App\Exceptions\PlanLimitReached;
use App\Models\CustomField;
use App\Models\IssueTypeField;
use App\Models\User;
use App\Models\Workspace;
use App\Support\FieldCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.6: the workspace field library, the only writer of `custom_fields`. Settings writes run in
 * Entitlements::locked (workspace row), then lock field rows FOR UPDATE; they never lock project or issue rows.
 */
class CustomFieldService
{
    public function __construct(private AuditLogger $audit, private Entitlements $entitlements) {}

    /** 11-R3: adds the catalog fields $workspace lacks (by key); Workspace::created calls it. */
    public function seed(Workspace $workspace): void
    {
        CustomField::insertOrIgnore(FieldCatalog::rows($workspace->id, now()));
    }

    /** @param array{name: string, type: string, options?: list<mixed>, help?: ?string, confirm?: bool} $data */
    public function create(Workspace $workspace, User $actor, array $data): CustomField
    {
        Gate::forUser($actor)->authorize('create', [CustomField::class, $workspace]);
        $data = $this->validated($data, ['name' => ['required', 'string', 'max:40'], 'type' => ['required', 'string'], 'help' => ['nullable', 'string', 'max:500']]);
        $type = FieldType::tryFrom($data['type']) ?? throw ValidationException::withMessages([
            'type' => "Unknown type \"{$data['type']}\". Types: ".implode(', ', array_column(FieldType::cases(), 'value')).'.',
        ]);
        $options = $this->options($type, $data['options'] ?? null, []);

        return $this->entitlements->locked($workspace, function () use ($workspace, $actor, $data, $type, $options) {
            $this->ensureRoomForOwn($workspace, creating: true);
            $all = $workspace->customFields()->get();
            $this->ensureNameFree($workspace, $data['name']);
            empty($data['confirm']) && $this->warnIfSimilar($all, $data['name'], 'Add');
            $field = new CustomField(['name' => $data['name'], 'options' => $options, 'help' => $data['help'] ?? null]);
            $field->forceFill(['workspace_id' => $workspace->id, 'key' => $this->newKey($all, $data['name']), 'type' => $type, 'catalog' => false])->save();
            $this->audit->log('field.created', $field, ['key' => $field->key, 'type' => $type->value, 'options' => $options ? array_column($options, 'name') : null], $workspace, $actor);

            return $field;
        });
    }

    /** 11-R2, 11-R8: name, options (renamed by id; ones still used can't go) and help. The key and type never change. */
    public function update(CustomField $field, User $actor, array $data): CustomField
    {
        if (array_key_exists('type', $data) && $data['type'] !== $field->type->value) {
            throw ValidationException::withMessages(['type' => "A field's type can't change. Make a new field instead."]);
        }
        $data = $this->validated($data, ['name' => ['sometimes', 'required', 'string', 'max:40'], 'help' => ['sometimes', 'nullable', 'string', 'max:500']], ['name', 'options', 'help', 'confirm']);
        $confirmed = ! empty($data['confirm']);
        unset($data['confirm']);

        return $this->write($field, $actor, 'update', function (CustomField $fresh, Workspace $workspace) use ($actor, $data, $confirmed) {
            if (isset($data['name']) && $data['name'] !== $fresh->name) {
                $this->ensureNameFree($workspace, $data['name'], $fresh->id);
                // 11-R2: a rename warns like a create does (the field itself doesn't count).
                $confirmed || $this->warnIfSimilar($workspace->customFields()->whereKeyNot($fresh->id)->get(), $data['name'], 'Rename to');
            }
            if (array_key_exists('options', $data)) {
                $data['options'] = $this->options($fresh->type, $data['options'], $fresh->options ?? [], max([0, ...array_column($fresh->allOptions(), 'id')]));
                $this->ensureOptionsUnused($fresh, array_diff(array_column($fresh->options ?? [], 'id'), array_column($data['options'] ?? [], 'id')), $actor);
            }
            $changes = array_filter($data, fn ($v, $k) => $fresh->{$k} !== $v, ARRAY_FILTER_USE_BOTH);
            if (! $changes) {
                return $fresh;
            }
            $shown = fn (array $values) => isset($values['options']) ? [...$values, 'options' => array_column($values['options'], 'name')] : $values;
            $before = $shown($fresh->only(array_keys($changes)));
            $stored = $changes;
            if (isset($changes['options'])) {
                // 11-D1: a removed option stays as a tombstone, so its id is never handed out again.
                $kept = array_column($changes['options'], 'id');
                $gone = array_filter($fresh->allOptions(), fn ($o) => ! in_array($o['id'], $kept, true));
                $stored['options'] = [...$changes['options'], ...array_map(fn ($o) => [...$o, 'removed' => true], array_values($gone))];
            }
            $fresh->update($stored);
            $this->audit->log('field.updated', $fresh, ['before' => $before, 'after' => $shown($changes)], $workspace, $actor);

            return $fresh;
        });
    }

    /** A field of $workspace by id (the settings routes); another workspace's id is a 404 like a missing one. */
    public function find(Workspace $workspace, int $id): CustomField
    {
        return $workspace->customFields()->whereKey($id)->first() ?? throw ValidationException::withMessages([
            'field' => "No field {$id} in this workspace. Fields: ".$workspace->customFields()->orderBy('name')->pluck('name')->implode(', ').'.',
        ])->status(404);
    }

    /** 11-R7: hidden from forms and choices; values, type bindings and exports keep it. */
    public function archive(CustomField $field, User $actor): CustomField
    {
        return $this->write($field, $actor, 'archive', function (CustomField $fresh, Workspace $workspace) use ($actor) {
            if (! $fresh->archived_at) {
                $fresh->forceFill(['archived_at' => now()])->save();
                $this->audit->log('field.archived', $fresh, [], $workspace, $actor);
            }

            return $fresh;
        });
    }

    /** 11-R6: an own field takes a slot again; a catalog field a type has is enabled again. */
    public function restore(CustomField $field, User $actor): CustomField
    {
        return $this->write($field, $actor, 'restore', function (CustomField $fresh, Workspace $workspace) use ($actor) {
            if (! $fresh->archived_at) {
                return $fresh;
            }
            if (! $fresh->catalog) {
                $this->ensureRoomForOwn($workspace);
            } elseif (IssueTypeField::where('custom_field_id', $fresh->id)->exists()) {
                $this->entitlements->ensureCount($workspace, Entitlement::CustomFieldsEnabledMax, $this->enabledCatalogCount($workspace));
            }
            $fresh->forceFill(['archived_at' => null])->save();
            $this->audit->log('field.restored', $fresh, [], $workspace, $actor);

            return $fresh;
        });
    }

    /** 11-R7: an own field with no value (soft-deleted issues included); its type bindings go with it (FK cascade). */
    public function delete(CustomField $field, User $actor): void
    {
        $this->write($field, $actor, 'delete', function (CustomField $fresh, Workspace $workspace) use ($actor) {
            if ($fresh->catalog) {
                throw ValidationException::withMessages(['field' => "Catalog fields can't be deleted. Archive it instead."]);
            }
            // A locking read: it sees a value committed while this waited for the field row.
            $issues = DB::table('issue_field_values')->where('custom_field_id', $fresh->id)->sharedLock()->distinct()->count('issue_id');
            if ($issues) {
                throw ValidationException::withMessages(['field' => "{$fresh->name} is used by {$issues} ".str('issue')->plural($issues).'. Archive it instead.']);
            }
            $fresh->delete();
            $this->audit->log('field.deleted', $fresh, ['key' => $fresh->key, 'type' => $fresh->type->value], $workspace, $actor);
        });
    }

    /**
     * A field of $workspace by key or name, in resolveMany()'s order. In a transaction the candidate rows are share-locked
     * until commit, so an archive, option change or delete of the field waits for the write that read it.
     */
    public function resolve(Workspace $workspace, string $ref, string $field = 'custom_fields'): CustomField
    {
        $ref = trim($ref);
        $candidates = $this->inLockOrder($workspace->id)->where(fn ($q) => $q->where('name', $ref)->orWhere('key', $ref))
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->get();
        $found = $this->resolveMany($candidates, [$ref])[0];

        return $found ?? throw ValidationException::withMessages([
            $field => "Unknown field \"{$ref}\". Fields in this workspace: ".$workspace->customFields()->live()->orderBy('id')->pluck('name')->implode(', ').'.',
        ]);
    }

    /**
     * Every locking read of fields goes through this: it reads, and so locks, the workspace's field rows in
     * (workspace_id, key) index order, which never changes (keys are fixed), so two writers can't lock them in opposite orders.
     */
    public function inLockOrder(int $workspaceId): Builder
    {
        return CustomField::query()->forceIndex('custom_fields_workspace_id_key_unique')->where('workspace_id', $workspaceId)->orderBy('key');
    }

    /**
     * 11-R7: issues and projects holding a value of each field, over the projects $viewer can see (soft-deleted issues
     * included, as delete counts them); `hidden` says more exist elsewhere, never how many or where.
     *
     * @return array<int, array{issues: int, projects: int, hidden: bool}> by field id
     */
    public function usage(Workspace $workspace, User $viewer): array
    {
        $visible = $viewer->accessibleProjects()->pluck('projects.id')->all() ?: [0];
        $in = implode(',', array_map('intval', $visible));

        return DB::table('issue_field_values')->join('custom_fields', 'custom_fields.id', '=', 'issue_field_values.custom_field_id')
            ->join('issues', 'issues.id', '=', 'issue_field_values.issue_id')->where('custom_fields.workspace_id', $workspace->id)
            ->groupBy('issue_field_values.custom_field_id')->orderBy('issue_field_values.custom_field_id')
            ->selectRaw("issue_field_values.custom_field_id as id, count(distinct case when issues.project_id in ({$in}) then issues.id end) as issues,
                count(distinct case when issues.project_id in ({$in}) then issues.project_id end) as projects, max(issues.project_id not in ({$in})) as hidden")
            ->get()->mapWithKeys(fn ($r) => [$r->id => ['issues' => (int) $r->issues, 'projects' => (int) $r->projects, 'hidden' => (bool) $r->hidden]])->all();
    }

    /** 11-R6: live catalog fields on at least one type. */
    public function enabledCatalogCount(Workspace $workspace): int
    {
        return $workspace->customFields()->where('catalog', true)->live()->whereExists(fn ($q) => $q->from('issue_type_fields')->whereColumn('custom_field_id', 'custom_fields.id'))->count();
    }

    /**
     * 11-R9: a type's default for $field as stored (option ids for selects), or null for none; refuses what isn't a valid value.
     * FieldValueService parses values of these kinds through it too, so a default and a value follow one rule.
     */
    public function defaultValue(CustomField $field, mixed $value, string $key): mixed
    {
        if ($value === null || $value === [] || $value === false) {
            return null;
        }
        $fail = fn (string $message) => throw ValidationException::withMessages([$key => $message]);
        if (! $field->type->takesDefault()) {
            $fail("{$field->name} can't have a default. Defaults are for select, multi-select, checkbox, number and short text fields.");
        }
        $options = collect($field->options ?? [])->pluck('name')->implode(', ');

        return match ($field->type) {
            FieldType::Select => is_string($value)
                ? ($field->option($value)['id'] ?? $fail("{$field->name} has no option \"{$value}\". Options: {$options}."))
                : $fail("{$field->name} takes an option name. Options: {$options}."),
            FieldType::MultiSelect => (function () use ($field, $value, $fail, $options) {
                if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn ($v) => ! is_string($v))) {
                    $fail("{$field->name} takes a list of option names. Options: {$options}.");
                }
                if (count($value) > FieldType::MULTI_MAX) {
                    $fail("{$field->name} takes at most ".FieldType::MULTI_MAX.' options.');
                }
                $ids = [];
                foreach ($value as $name) {
                    $id = $field->option($name)['id'] ?? $fail("{$field->name} has no option \"{$name}\". Options: {$options}.");
                    in_array($id, $ids, true) && $fail("{$field->name} lists \"{$name}\" twice.");
                    $ids[] = $id;
                }

                return $ids;
            })(),
            FieldType::Checkbox => $value === true ? true : $fail("{$field->name} takes true or false."),
            // Kept as the normal string: no float on the way, so every digit reads back.
            FieldType::Number => self::number($value) ?? $fail("{$field->name} takes a number with ".FieldType::NUMBER_RULE.'.'),
            FieldType::ShortText => is_string($value) && ($s = trim($value)) !== '' && mb_strlen($s) <= FieldType::SHORT_MAX ? $s : $fail("{$field->name} takes text up to ".FieldType::SHORT_MAX.' characters.'),
        };
    }

    /**
     * A number value (or a stored decimal(20,4) string) in its one normal form: no leading zeros, no trailing zeros after
     * the point, no "-0" ("0012.50" is "12.5"), or null when it breaks FieldType's digit rule or isn't a plain decimal.
     * A JSON float is read in its shortest exact form, so 1e16 and INF are refused. Values are compared and logged in
     * this form, so two different numbers never read the same.
     */
    public static function number(mixed $value): ?string
    {
        $s = match (true) {
            is_int($value) => (string) $value,
            is_float($value) => (string) json_encode($value),
            is_string($value) => trim($value),
            default => '',
        };
        if (strlen($s) > 64 || ! preg_match('/^(-?)(\d+)(?:\.(\d+))?\z/', $s, $m)) {
            return null;
        }
        [$int, $fraction] = [ltrim($m[2], '0'), rtrim($m[3] ?? '', '0')];
        if (strlen($fraction) > FieldType::NUMBER_DECIMALS || strlen($int) + strlen($fraction) > FieldType::NUMBER_DIGITS) {
            return null;
        }
        $n = ($int === '' ? '0' : $int).($fraction === '' ? '' : ".{$fraction}");

        return $n === '0' ? $n : $m[1].$n;
    }

    /**
     * Which of $fields each of $refs names, the one order every field lookup uses (issue input, filters, plain-English
     * search, resolve()): the exact key (binary: keys are fixed, 11-R2, so saved filters and agents keep their field after
     * a rename), else a name in any case, else a key in any case (by the connection's collation, the columns' own). One
     * query over the given rows only: it reads no table, so it takes no lock and sees exactly the rows the caller locked.
     *
     * @param  Collection<int, CustomField>  $fields
     * @param  list<string>  $refs
     * @param  bool  $capped  at most 50 refs, for input a person or agent sent; an Undo's own values aren't capped
     * @return list<?CustomField> in $refs' order (null when unknown)
     */
    public function resolveMany(Collection $fields, array $refs, bool $capped = true): array
    {
        $refs = array_map(fn ($r) => trim((string) $r), array_values($refs));
        $capped && count($refs) > 50 && throw ValidationException::withMessages(['custom_fields' => 'At most 50 fields per request.']);
        $found = array_fill(0, count($refs), null);
        if (! $refs || $fields->isEmpty()) {
            return $found;
        }
        $rows = fn (int $n, string $cols) => implode(' union all ', array_fill(0, $n, "select {$cols}"));
        $matches = DB::select(
            'select r.i, f.id from ('.$rows(count($refs), '? as ref, ? as i').') r join ('.$rows($fields->count(), '? as id, ? as name, ? as k').') f'
            .' on f.name = r.ref or f.k = r.ref order by r.i, case when cast(f.k as binary) = cast(r.ref as binary) then 3 when f.name = r.ref then 2 else 1 end',
            [...collect($refs)->flatMap(fn ($r, $i) => [$r, $i]), ...$fields->flatMap(fn ($f) => [$f->id, $f->name, $f->key])],
        );
        $byId = $fields->keyBy('id');
        foreach ($matches as $m) {
            $found[(int) $m->i] = $byId[(int) $m->id]; // the best match sorts last, so it wins
        }

        return $found;
    }

    /**
     * Locks the workspace row (Entitlements::locked), then the field row, checks $ability on the fresh row (its value
     * read can't race a value write, which share-locks the field), then runs $write.
     */
    private function write(CustomField $field, User $actor, string $ability, \Closure $write): mixed
    {
        $workspace = Workspace::findOrFail($field->workspace_id);

        return $this->entitlements->locked($workspace, function () use ($field, $actor, $ability, $write, $workspace) {
            $fresh = CustomField::whereKey($field->id)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['field' => "{$field->name} no longer exists."])->status(404);
            Gate::forUser($actor)->authorize($ability, $fresh);

            return $write($fresh, $workspace);
        });
    }

    /**
     * 11-R6, 11-D2: what the Fields page shows and ensureRoomForOwn enforces: the cap is a product rule in every edition,
     * the plan can only lower it.
     *
     * @return array{own: int, cap: int, catalog_only: bool, enabled: int, enabled_max: ?int}
     */
    public function limits(Workspace $workspace): array
    {
        $max = $this->entitlements->get($workspace, Entitlement::CustomFieldsOwnMax);

        return [
            'own' => $workspace->customFields()->where('catalog', false)->live()->count(),
            'cap' => min((int) config('pm.custom_fields_cap'), $max ?? PHP_INT_MAX),
            'catalog_only' => $this->entitlements->get($workspace, Entitlement::CustomFieldsMode) === 'catalog_only',
            'enabled' => $this->enabledCatalogCount($workspace),
            'enabled_max' => $this->entitlements->get($workspace, Entitlement::CustomFieldsEnabledMax),
        ];
    }

    /** 11-R6: own fields need custom_fields_mode full and a free slot under min(cap, custom_fields_own_max). */
    private function ensureRoomForOwn(Workspace $workspace, bool $creating = false): void
    {
        ['own' => $own, 'cap' => $cap, 'catalog_only' => $catalogOnly] = $this->limits($workspace);
        if ($catalogOnly) {
            throw new PlanLimitReached(Entitlement::CustomFieldsMode, 0, $own);
        }
        if ($cap < (int) config('pm.custom_fields_cap')) {
            $this->entitlements->ensureCount($workspace, Entitlement::CustomFieldsOwnMax, $own);
        } elseif ($own >= $cap) {
            throw ValidationException::withMessages(['field' => "You have {$own} custom fields, the most a workspace can have. Archive one you no longer use, or enable a catalog field."]);
        }
        // CR2: archived own fields keep their row, so a create counts them too (a restore adds no row).
        if ($creating && ($total = $workspace->customFields()->where('catalog', false)->count()) >= (int) config('pm.custom_fields_total_cap')) {
            // shortcut: names at most 10 archived fields, when workspaces hit the cap often enough to need a picker.
            $archived = $workspace->customFields()->where('catalog', false)->whereNotNull('archived_at')->orderBy('name')->limit(10)->pluck('name');
            throw ValidationException::withMessages(['field' => "You have {$total} custom fields counting archived ones, the most a workspace can have."
                .($archived->isEmpty() ? '' : ' Delete archived fields you no longer need: '.$archived->implode(', ').'.')]);
        }
    }

    /** The column's collation decides (any case, any accent), as the unique index and `resolve` do. */
    private function ensureNameFree(Workspace $workspace, string $name, ?int $except = null): void
    {
        if (str_contains($name, ',')) {
            throw ValidationException::withMessages(['name' => "A field name can't contain a comma."]);
        }
        if ($workspace->customFields()->where('name', $name)->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['name' => "A field named \"{$name}\" already exists. Pick another name."]);
        }
    }

    /** 11-R2: refuses with `field_similar` ("Severity already exists (Bugs catalog). Add Severiti anyway?") until the caller confirms. */
    private function warnIfSimilar(Collection $others, string $name, string $ask): void
    {
        if ($similar = $this->similar($others, $name)) {
            $where = array_filter([$similar->catalog ? FieldCatalog::group($similar->key).' catalog' : null, $similar->archived_at ? 'archived' : null]);
            throw ValidationException::withMessages(['field_similar' => "{$similar->name} already exists".($where ? ' ('.implode(', ', $where).')' : '').". {$ask} {$name} anyway?"]);
        }
    }

    /** 11-R2: equal after lowercasing, dropping non-letters/digits and a trailing "s", or one edit apart when both have 5+. */
    private function similar(Collection $fields, string $name): ?CustomField
    {
        $norm = fn (string $s) => preg_replace('/s$/', '', preg_replace('/[^a-z0-9]/', '', Str::ascii(mb_strtolower($s))));
        $mine = $norm($name);

        return $fields->sortBy('id')->first(function (CustomField $f) use ($norm, $mine) {
            $theirs = $norm($f->name);

            return $theirs === $mine || (strlen($mine) >= 5 && strlen($theirs) >= 5 && levenshtein($mine, $theirs) <= 1);
        });
    }

    /** 11-R2: a readable key from the name, `_2`, `_3`… past any key in the workspace (archived and catalog included). */
    private function newKey(Collection $all, string $name): string
    {
        $base = Str::slug(Str::ascii($name), '_');
        $base = preg_match('/^[a-z][a-z0-9_]+$/', $base) ? $base : trim('field_'.$base, '_');
        $taken = $all->pluck('key')->all();
        for ($n = 1; ; $n++) {
            $suffix = $n === 1 ? '' : "_{$n}";
            $key = rtrim(substr($base, 0, 40 - strlen($suffix)), '_').$suffix;
            if (! in_array($key, $taken, true)) {
                return $key;
            }
        }
    }

    /**
     * 11-R8: the field's options from input: names, or {id, name} to rename one. A name equal to an existing option keeps
     * its id; new ones get ids above $highWater (removed ones included), so an id is never reused. @return list<array{id: int, name: string}>|null
     */
    private function options(FieldType $type, mixed $input, array $existing, int $highWater = 0): ?array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['options' => $message]);
        if (! $type->hasOptions()) {
            $input === null || $input === [] || $fail('Only select and multi-select fields have options.');

            return null;
        }
        is_array($input) && array_is_list($input) && $input !== [] || $fail('A select field needs at least one option.');
        count($input) <= 100 || $fail('A field has at most 100 options.');

        $items = array_map(fn ($o) => match (true) {
            is_string($o) => ['id' => null, 'name' => trim($o)],
            is_array($o) && is_string($o['name'] ?? null) && (! isset($o['id']) || is_int($o['id'])) => ['id' => $o['id'] ?? null, 'name' => trim($o['name'])],
            default => $fail('Each option is a name, or {id, name} to rename one.'),
        }, $input);
        $claimed = array_filter(array_column($items, 'id'));
        $next = max([$highWater, ...array_column($existing, 'id'), ...$claimed]) + 1;
        $seen = [];
        foreach ($items as &$item) {
            $name = $item['name'];
            $name !== '' || $fail('An option needs a name.');
            mb_strlen($name) <= 60 || $fail('An option name is at most 60 characters.');
            str_contains($name, ',') && $fail("An option name can't contain a comma.");
            // Lowercase none is the Empty filter keyword (FilterService::fieldValue); older ones were renamed to None by a migration.
            $name === 'none' && $fail('Option name "none" is kept for the Empty filter. Use None instead.');
            isset($seen[$lower = mb_strtolower($name)]) && $fail("\"{$name}\" is listed twice.");
            $seen[$lower] = true;
            if ($item['id'] !== null) {
                in_array($item['id'], array_column($existing, 'id'), true)
                    || $fail("Option {$item['id']} doesn't exist. Options: ".implode(', ', array_column($existing, 'name')).'.');
            } else {
                $same = collect($existing)->first(fn ($o) => mb_strtolower($o['name']) === $lower && ! in_array($o['id'], $claimed, true));
                $item['id'] = $same['id'] ?? $next++;
            }
        }
        count(array_unique(array_column($items, 'id'))) === count($items) || $fail('Each option id can be listed once.');

        return $items;
    }

    /**
     * 11-R8: an option still held by a value (soft-deleted issues and archived projects included, counted apart) or a type's default can't be removed.
     * When the person can see some live ones, `options_link` is the Search page filtered to the option (their projects only).
     */
    private function ensureOptionsUnused(CustomField $field, array $removed, User $actor): void
    {
        if (! $removed) {
            return;
        }
        $in = implode(',', array_map('intval', $actor->accessibleProjects()->pluck('projects.id')->all() ?: [0]));
        // One plain read (no row locks: a settings write never locks project or issue rows; every value write holds the workspace row shared until commit, so none lands meanwhile) for every removed option: issues holding it, and how many of those the person can see.
        // Seen: what Search lists (live, active project); deleted and archived-project issues are counted apart.
        $used = DB::table('issue_field_values')->join('issues', 'issues.id', '=', 'issue_field_values.issue_id')
            ->join('projects', 'projects.id', '=', 'issues.project_id')
            ->where('custom_field_id', $field->id)->whereIn('value_number', $removed)->groupBy('value_number')
            ->selectRaw("value_number, count(distinct issues.id) as total,
                count(distinct case when issues.project_id in ({$in}) and issues.deleted_at is null and projects.archived_at is null then issues.id end) as seen,
                count(distinct case when issues.project_id in ({$in}) and issues.deleted_at is not null then issues.id end) as deleted,
                count(distinct case when issues.project_id in ({$in}) and issues.deleted_at is null and projects.archived_at is not null then issues.id end) as archived")
            ->get()->keyBy(fn ($r) => (int) $r->value_number);
        foreach ($removed as $id) {
            $name = collect($field->options)->firstWhere('id', $id)['name'];
            if ($row = $used->get($id)) {
                [$seen, $deleted, $archived] = [(int) $row->seen, (int) $row->deleted, (int) $row->archived];
                $counts = array_values(array_filter([
                    $seen ? "{$seen} ".str('issue')->plural($seen) : null,
                    $deleted ? "{$deleted} deleted ".str('issue')->plural($deleted) : null,
                    $archived ? ($archived === 1 ? '1 issue in an archived project' : "{$archived} issues in archived projects") : null,
                ]));
                $more = $seen + $deleted + $archived < (int) $row->total ? ($counts ? ', and others in projects you can\'t see' : ' in projects you can\'t see') : '';
                $count = ' '.($counts ? collect($counts)->join(', ', ' and ') : 'issues');
                $gone = ($deleted ? ' Deleted issues are removed for good '.PurgeDeletedIssues::DAYS.' days after deletion.' : '')
                    .($archived ? ' Restore an archived project to change its issues.' : '');
                throw ValidationException::withMessages(['options' => "{$name} is used by{$count}{$more}. Change them first.{$gone}", ...($seen ? [
                    'options_link' => route('search', ['workspace' => Workspace::whereKey($field->workspace_id)->value('slug')], false).'?'.http_build_query(['custom_fields' => [$field->key => [$name]]]),
                ] : [])]);
            }
            // JSON_CONTAINS matches a select's id and a multi-select's list alike.
            $types = IssueTypeField::join('issue_types', 'issue_types.id', '=', 'issue_type_fields.issue_type_id')
                ->where('issue_type_fields.custom_field_id', $field->id)->whereJsonContains('issue_type_fields.default', $id)->orderBy('issue_types.name')->pluck('issue_types.name');
            if ($types->isNotEmpty()) {
                throw ValidationException::withMessages(['options' => "{$name} is the default on {$types->implode(', ')}. Change the default first."]);
            }
        }
    }

    /** Trims the name and help, checks $rules, and keeps only $keys (`options` and `confirm` are checked by their own code). */
    private function validated(array $data, array $rules, array $keys = ['name', 'type', 'options', 'help', 'confirm']): array
    {
        foreach (['name', 'help'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $data[$key] = trim($data[$key]) === '' && $key === 'help' ? null : trim($data[$key]);
            }
        }
        Validator::make($data, $rules)->validate();

        return array_intersect_key($data, array_flip($keys));
    }
}
