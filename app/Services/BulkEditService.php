<?php

namespace App\Services;

use App\Enums\SprintState;
use App\Events\ProjectChanged;
use App\Exceptions\EditConflict;
use App\Exceptions\WorkspaceNotWritable;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\CustomField;
use App\Models\Issue;
use App\Models\IssueTypeField;
use App\Models\Project;
use App\Models\Status;
use App\Models\User;
use App\Policies\ProjectPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.12, 4-R15 to 4-R18: web bulk edit. preview() resolves the selection into visible keys and versions and says up
 * front what is skipped and what warns; apply() updates each issue in its own transaction through one IssueService::update
 * call; undo() puts the batch back. Each issue is checked on its own (policy, project, version).
 */
class BulkEditService
{
    /** Change => the issue field it writes (UndoService::forUpdate's names). */
    private const FIELDS = ['assignee' => 'assignee', 'group' => 'group', 'status' => 'status', 'priority' => 'priority', 'labels_add' => 'labels', 'labels_remove' => 'labels', 'fix_versions_add' => 'fix_versions', 'fix_versions_remove' => 'fix_versions', 'affects_versions_add' => 'affects_versions', 'affects_versions_remove' => 'affects_versions', 'sprint' => 'sprint', 'estimate' => 'estimate', 'custom_fields' => 'custom_fields'];

    private const VERSIONS = ['fix_versions', 'affects_versions'];

    /** update()'s answer when the issue already had every value (IssueService::update left its version alone). */
    private const UNCHANGED = 'unchanged';

    /** The first refusal a write met under its locks in this apply() (suspension, archive, plan limit). */
    private ?string $refused = null;

    /** Set once a refusal is the whole workspace's: apply() then tries no more. */
    private ?string $closed = null;

    public function __construct(private IssueService $issues, private UndoService $undo, private LinkService $links, private StatusService $statuses, private CurrentWorkspace $current, private CustomFieldService $fields, private FieldValueService $fieldValues) {}

    /** 4-D2: the most issues one bulk edit takes. */
    public static function limit(): int
    {
        return max(1, (int) config('pm.bulk_limit'));
    }

    public static function tooMany(): string
    {
        return 'Bulk edit works on up to '.self::limit().' issues. Narrow the filters.';
    }

    /**
     * $selection: `keys` (explicit; hidden, deleted and unknown ones are dropped) or `filter` ("all N matching").
     *
     * @return array{items: list<array{key: string, version: int}>, skipped: list<array{key: string, reason: string}>, unchanged: list<string>, warned: list<array{key: string, message: string}>}
     */
    public function preview(User $user, array $selection, array $changes): array
    {
        $query = isset($selection['keys']) ? $this->keyed($user, $selection['keys']) : $this->issues->query($user, null, $selection['filter'] ?? []);
        if ((clone $query)->reorder()->count() > self::limit()) {
            throw ValidationException::withMessages(['bulk' => self::tooMany()]);
        }

        $out = ['items' => [], 'skipped' => [], 'unchanged' => [], 'warned' => []];
        $field = isset($changes['custom_fields']) ? $this->bulkField($changes['custom_fields']) : null;
        $fieldRows = new \ArrayObject;
        $check = $this->checker($user, $changes, $field, $fieldRows);
        $wip = $this->wipCheck();
        foreach ($query->with(['project', 'status', 'labels', 'fixVersions', 'affectsVersions', 'assignee', 'group', 'sprint', ...($field ? ['fieldValues'] : [])])->get() as $issue) {
            [$reason, $status] = $check($issue);
            if ($reason) {
                $out['skipped'][] = ['key' => $issue->key, 'reason' => $reason];

                continue;
            }
            if ($this->unchanged($issue, $changes, $status, $field, $fieldRows)) {
                $out['unchanged'][] = $issue->key;

                continue;
            }
            $out['items'][] = ['key' => $issue->key, 'version' => $issue->version];
            // One entry per kind, coded as the apply's refusal is keyed: `confirm` (2-D4), `wip_limit` (10-R10).
            if ($status && $links = $this->links->warnings($issue, $status, $user)) {
                $out['warned'][] = ['key' => $issue->key, 'code' => 'confirm', 'message' => implode(' ', $links)];
            }
            if ($status && $question = $wip($issue, $status)) {
                $out['warned'][] = ['key' => $issue->key, 'code' => 'wip_limit', 'message' => $question];
            }
        }

        return $out;
    }

    /**
     * The keys and versions preview() gave (the filter is never run again). Without $confirm, any 2-D4 warning names every
     * warned issue and nothing is saved. A stale issue is skipped. `undo` is the batch's Undo as an encrypted token bound to
     * $user and the workspace (null when nothing changed), so the Undo route can't be used as a general bulk update.
     *
     * @param  list<array{key: string, version: int}>  $items
     *                                                         A refusal landing partway (suspension, archive) skips what it refuses and is `refused`; `undo` covers what was applied.
     * @return array{applied: list<string>, skipped: list<array{key: string, reason: string}>, unchanged: list<string>, undo: ?string, refused: ?string}
     */
    public function apply(User $user, array $items, array $changes, bool $confirm): array
    {
        if (count($items) > self::limit()) {
            throw ValidationException::withMessages(['bulk' => self::tooMany()]);
        }
        $found = $this->keyed($user, array_column($items, 'key'))->with(['project', 'status', 'labels', 'fixVersions', 'affectsVersions', 'sprint'])->get()->keyBy(fn (Issue $i) => $i->key);
        $field = isset($changes['custom_fields']) ? $this->bulkField($changes['custom_fields']) : null;
        $fieldRows = new \ArrayObject;
        $check = $this->checker($user, $changes, $field, $fieldRows);

        if (! empty($changes['delete'])) {
            // Level −1 issues first, so each gets its own delete (and restore) rather than going with its parent (9-R9).
            $level = fn (array $item) => ($found[strtoupper($item['key'])] ?? null)?->issueType->level ?? 0;
            usort($items, fn ($a, $b) => (int) ($level($a) >= 0) <=> (int) ($level($b) >= 0));
        }
        if (! $confirm && isset($changes['status'])) {
            // Only issues still at their previewed version: a stale one is skipped below, not named.
            $versions = collect($items)->mapWithKeys(fn ($i) => [strtoupper($i['key']) => (int) $i['version']]);
            $wip = $this->wipCheck();
            $targets = $found->filter(fn (Issue $issue, string $key) => $issue->version === $versions[$key])
                ->map(fn (Issue $issue) => [$issue, ($c = $check($issue)) && ! $c[0] ? $c[1] : null])->filter(fn ($t) => $t[1]);
            $refusal = array_filter([
                'confirm' => $targets->flatMap(fn ($t) => $this->links->warnings($t[0], $t[1], $user))->implode(' '),
                'wip_limit' => $targets->map(fn ($t) => $wip($t[0], $t[1]))->filter()->implode(' '),
            ]);
            if ($refusal) {
                throw ValidationException::withMessages($refusal);
            }
        }

        $applied = $skipped = $unchanged = [];
        $undo = ['items' => [], 'restore' => []];
        $this->refused = $this->closed = null;
        ProjectChanged::batched(function () use ($user, $items, $changes, $confirm, $found, $check, &$applied, &$skipped, &$unchanged, &$undo) {
            foreach ($items as $item) {
                $key = strtoupper($item['key']);
                $issue = $found[$key] ?? null;
                $reason = match (true) {
                    $this->closed !== null => $this->closed,
                    ! $issue => "{$key} was not found.",
                    $issue->version !== (int) $item['version'] => "{$key} changed since you selected it.",
                    default => $check($issue)[0],
                };
                if (! $reason) {
                    $reason = empty($changes['delete']) ? $this->update($user, $issue, $item['version'], $changes, $confirm, $undo) : $this->delete($user, $issue, $item['version'], $undo);
                }
                match (true) {
                    $reason === self::UNCHANGED => $unchanged[] = $key,
                    (bool) $reason => $skipped[] = ['key' => $key, 'reason' => $reason],
                    default => $applied[] = $key,
                };
            }
        });

        $token = $undo['items'] || $undo['restore'] ? Crypt::encrypt(['user_id' => $user->id, 'workspace_id' => $this->current->id(), ...$undo]) : null;

        return ['applied' => $applied, 'skipped' => $skipped, 'unchanged' => $unchanged, 'undo' => $token, 'refused' => $this->refused];
    }

    /**
     * 4-R17: in reverse, each issue back to its data (as an Undo: no 2-D4 confirm, no date shift), and deleted ones restored.
     * An issue changed since is skipped.
     *
     * @param  string  $token  apply()'s `undo`; refused unless made for $user in this workspace
     * @return array{applied: list<string>, skipped: list<array{key: string, reason: string}>}
     */
    public function undo(User $user, string $token): array
    {
        try {
            $undo = Crypt::decrypt($token);
        } catch (DecryptException) {
            $undo = null;
        }
        if (! is_array($undo) || ($undo['user_id'] ?? null) !== $user->id || ($undo['workspace_id'] ?? null) !== $this->current->id()) {
            throw ValidationException::withMessages(['undo' => "This Undo can't be used any more."]);
        }
        if (count($undo['items'] ?? []) + count($undo['restore'] ?? []) > self::limit()) {
            throw ValidationException::withMessages(['undo' => self::tooMany()]);
        }
        $applied = $skipped = [];
        ProjectChanged::batched(function () use ($user, $undo, &$applied, &$skipped) {
            foreach (array_reverse($undo['restore'] ?? []) as ['key' => $key, 'activity_id' => $deletion]) {
                $stale = "{$key} changed since, so it wasn't undone.";
                $reason = $this->attempt(function () use ($user, $key, $deletion, $stale) {
                    try {
                        $issue = $this->issues->resolveDeleted($user, $key);
                    } catch (ValidationException) {
                        // Back already (restored with its parent, or by someone else) is done; purged or hidden now reads as changed.
                        return $this->issues->peek($user, $key) ? null : $stale;
                    }
                    if ((int) $issue->activities()->where('action', 'deleted')->max('id') !== (int) $deletion) {
                        // Deleted again since (even in the same second): that later deletion isn't this batch's to undo.
                        return $stale;
                    }
                    if ($user->cannot('delete', $issue)) {
                        return "You can't restore {$issue->key}.";
                    }
                    try {
                        $this->issues->restore($issue, $user);
                    } catch (ValidationException $e) {
                        // Restored by someone else at the same moment: done, as when it was back already above.
                        if ($e->status !== 404 || ! $this->issues->peek($user, $key)) {
                            throw $e;
                        }
                    }
                }, $stale);
                $reason ? $skipped[] = ['key' => $key, 'reason' => $reason] : $applied[] = $key;
            }
            foreach (array_reverse($undo['items'] ?? []) as $item) {
                $stale = "{$item['key']} changed since, so it wasn't undone.";
                $reason = $this->attempt(function () use ($user, $item, $stale) {
                    $issue = $this->issues->peek($user, $item['key']);
                    if (! $issue) {
                        return $stale;
                    }
                    if ($user->cannot('update', $issue)) {
                        return "You can't edit {$issue->key}.";
                    }
                    $this->issues->update($issue, $user, [...$item['data'], 'version' => (int) $item['version']], 'undid');
                }, $stale);
                $reason ? $skipped[] = ['key' => $item['key'], 'reason' => $reason] : $applied[] = $item['key'];
            }
        });

        return ['applied' => $applied, 'skipped' => $skipped];
    }

    /** One issue: all fields in one update with the version read at preview; its Undo data goes in $undo. Null, UNCHANGED, or why it was skipped. */
    private function update(User $user, Issue $issue, int $version, array $changes, bool $confirm, array &$undo): ?string
    {
        $data = collect($changes)->only(['assignee', 'group', 'status', 'priority', 'sprint', 'custom_fields'])->all();
        if (array_key_exists('estimate', $changes)) {
            // 10-R2: in each issue's project unit; UndoService puts it back through that column.
            $data['estimate'] = $changes['estimate'];
        }
        if (isset($changes['labels_add']) || isset($changes['labels_remove'])) {
            $data['labels'] = $this->labels($issue, $changes);
            if (count($data['labels']) > 20) {
                // The issue rules' cap (StoreIssueRequest), which the batch Undo would also hit.
                return "{$issue->key} would have more than 20 labels.";
            }
        }
        foreach (self::VERSIONS as $field) {
            if (isset($changes["{$field}_add"]) || isset($changes["{$field}_remove"])) {
                $data[$field] = $this->versionNames($issue, $field, $changes);
                if (count($data[$field]) > 20) {
                    return "{$issue->key} would have more than 20 versions in {$field}.";
                }
            }
        }
        $before = $this->undo->forUpdate($issue, array_values(array_unique(array_intersect_key(self::FIELDS, $changes))), $user, array_keys($changes['custom_fields'] ?? []));

        return $this->attempt(function () use ($user, $issue, $version, $data, $confirm, $before, &$undo) {
            $issue = $this->issues->update($issue, $user, [...$data, 'version' => $version, 'confirm' => $confirm]);
            if ($issue->version === $version) {
                return self::UNCHANGED;
            }
            // Lean: only the fields this batch wrote, per issue.
            $undo['items'][] = ['key' => $issue->key, 'version' => $this->undo->token($issue), 'data' => $before];
        }, "{$issue->key} changed since you selected it.");
    }

    /** The issue's label names after labels_add / labels_remove (case-insensitive). */
    private function labels(Issue $issue, array $changes): array
    {
        $remove = array_map(Str::lower(...), $changes['labels_remove'] ?? []);

        return $issue->labels->pluck('name')->reject(fn ($n) => in_array(Str::lower($n), $remove, true))->merge($changes['labels_add'] ?? [])
            ->unique(fn ($n) => Str::lower($n))->values()->all();
    }

    /** The issue's version names in $field after its _add / _remove (case-insensitive). */
    private function versionNames(Issue $issue, string $field, array $changes): array
    {
        $remove = array_map(Str::lower(...), $changes["{$field}_remove"] ?? []);

        return $issue->{Str::camel($field)}->pluck('name')->reject(fn ($n) => in_array(Str::lower($n), $remove, true))->merge($changes["{$field}_add"] ?? [])
            ->unique(fn ($n) => Str::lower($n))->values()->all();
    }

    /** Whether $changes would leave $issue as it is ($status: the target the project rule resolved). Delete always changes. */
    private function unchanged(Issue $issue, array $changes, ?Status $status, ?CustomField $field, \ArrayObject $fieldRows): bool
    {
        $same = fn (?string $a, ?string $b) => Str::lower(trim((string) $a)) === Str::lower(trim((string) $b));
        $labels = fn (array $names) => collect($names)->map(fn ($n) => Str::lower(trim($n)))->unique()->sort()->values()->all();

        return empty($changes['delete'])
            && (! $field || $this->sameField($issue, $field, $fieldRows))
            && (! array_key_exists('assignee', $changes) || $same($issue->assignee?->email, $changes['assignee']))
            && (! array_key_exists('group', $changes) || $same($issue->group?->name, $changes['group']) || $same($issue->group?->handle, $changes['group']))
            && (! $status || $status->id === $issue->status_id)
            && (! isset($changes['priority']) || $issue->priority->value === $changes['priority'])
            && (! array_key_exists('sprint', $changes) || $same($issue->sprint?->name, $changes['sprint']))
            && (! array_key_exists('estimate', $changes) || ($changes['estimate'] === null ? $issue->estimate() === null : $issue->estimate() !== null && (float) $issue->estimate() === (float) $changes['estimate']))
            && (! isset($changes['labels_add']) && ! isset($changes['labels_remove'])
                || $labels($this->labels($issue, $changes)) === $labels($issue->labels->pluck('name')->all()))
            && collect(self::VERSIONS)->every(fn ($field) => ! isset($changes["{$field}_add"]) && ! isset($changes["{$field}_remove"])
                || $labels($this->versionNames($issue, $field, $changes)) === $labels($issue->{Str::camel($field)}->pluck('name')->all()));
    }

    /** Soft delete, if the issue is still at the version read at preview. */
    private function delete(User $user, Issue $issue, int $version, array &$undo): ?string
    {
        $ids = $this->issues->withSubtaskIds($issue);

        $stale = "{$issue->key} changed since you selected it.";

        // Not an arrow function: that would copy $undo.
        return $this->attempt(function () use ($user, $issue, $version, $ids, $stale, &$undo) {
            return DB::transaction(function () use ($user, $issue, $version, $ids, $stale, &$undo) {
                // IssueService::delete's project and workspace rows, then its issue rows in id order (CLAUDE.md lock order).
                EnsureWorkspaceWritable::lockProject($issue->project_id);
                $current = $this->issues->lockRows($ids)->get($issue->id);
                if (! $current || $current->trashed() || $current->version !== $version) {
                    return $stale;
                }
                // Bound to this deletion's activity row, so a replayed token can't restore a later one.
                $undo['restore'][] = ['key' => $issue->key, 'activity_id' => $this->issues->delete($issue, $user)->id];

                return null;
            });
        }, $stale);
    }

    /**
     * 10-R10: fn (Issue, Status) => the WIP question for that issue, or null. Counts the batch's earlier moves into the same
     * column, so each issue that would go over is named. Read without a lock: apply's own moves check again under it.
     */
    private function wipCheck(): \Closure
    {
        $projects = $limits = $added = [];

        return function (Issue $issue, Status $to) use (&$projects, &$limits, &$added): ?string {
            // Epics and above never count (10-R10); the cache key below has no level, so they must leave before it.
            if ($issue->issueType->level >= 1) {
                return null;
            }
            // One query per project with no limits; a null lookup is cached too (array_key_exists, not ??=).
            if (! ($projects[$issue->project_id] ??= $this->issues->hasWipLimits($issue->project))) {
                return null;
            }
            $key = "{$issue->project_id}:{$issue->status_id}:{$to->id}";
            $wip = array_key_exists($key, $limits) ? $limits[$key] : $limits[$key] = $this->issues->wipLimit($issue, $to);
            if (! $wip) {
                return null;
            }
            $wip['count'] += $added[$wip['column_id']] ?? 0;
            $added[$wip['column_id']] = ($added[$wip['column_id']] ?? 0) + 1;

            return $wip['count'] >= $wip['limit'] ? IssueService::wipQuestion($wip, $issue->key) : null;
        };
    }

    /** Run one issue's change; a refusal becomes its skip reason ($stale for a version conflict). */
    private function attempt(\Closure $run, string $stale): ?string
    {
        try {
            return $run();
        } catch (EditConflict) {
            return $stale;
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        } catch (AuthorizationException $e) {
            // Refused under the write's locks: nothing of this issue was written, and the batch keeps its Undo.
            $this->refused ??= $e->getMessage();
            if ($e instanceof WorkspaceNotWritable) {
                $this->closed = $e->getMessage();
            }

            return $e->getMessage();
        }
    }

    /**
     * fn (Issue) => [skip reason or null, the target Status or null]: the policy and the project rules (status, open sprint,
     * labels, assignee, team), worked out once per project. 11-R16: $field is the one a `custom_fields` change names; the closure
     * fills $fieldRows (per project and type, the rows it resolves to or why not) as it runs.
     */
    private function checker(User $user, array $changes, ?CustomField $field, \ArrayObject $fieldRows): \Closure
    {
        $ability = empty($changes['delete']) ? 'update' : 'delete';
        $projects = [];

        return function (Issue $issue) use ($user, $changes, $ability, &$projects, $field, $fieldRows) {
            $project = $issue->project;
            $projects[$project->id] ??= [$user->can($ability, $issue), ...$this->projectRule($project, $changes)];
            [$allowed, $reason, $status] = $projects[$project->id];
            // CR4: per issue, as the one already in that sprint is left unchanged.
            if (isset($changes['sprint']) && ! $project->sprints_enabled) {
                $reason = SprintService::offRefusal($project, $issue->sprint, $changes['sprint']) ?? $reason;
            }

            return match (true) {
                ! $project->isWritable() => [ProjectPolicy::archived($project), null],
                ! $allowed => [$ability === 'delete' ? "You can't delete {$issue->key}." : "You can't edit {$issue->key}.", null],
                default => [$reason ?? $this->versionRefusal($issue, $changes) ?? $this->fieldRefusal($issue, $changes, $field, $fieldRows), $status],
            };
        };
    }

    /** 11-R16: the one field a change names, live, in this workspace (an unknown one lists the workspace's fields). */
    private function bulkField(array $change): CustomField
    {
        $field = $this->fields->resolve($this->current->get(), (string) array_key_first($change));

        return $field->archived_at ? throw ValidationException::withMessages(['custom_fields' => "{$field->name} is archived."]) : $field;
    }

    /** 11-R16: "Task has no Severity", or the value's refusal for this project and type (worked out once per pair). */
    private function fieldRefusal(Issue $issue, array $changes, ?CustomField $field, \ArrayObject $fieldRows): ?string
    {
        if (! $field) {
            return null;
        }
        $type = $issue->issueType;
        $fieldRows[$issue->project_id.':'.$type->id] ??= (function () use ($issue, $type, $changes, $field) {
            if (! IssueTypeField::where('issue_type_id', $type->id)->where('custom_field_id', $field->id)->exists()) {
                return "{$type->name} has no {$field->name}";
            }
            try {
                return $this->fieldValues->resolve($issue->project, $type, $changes['custom_fields'], $issue)[$field->id] ?? [];
            } catch (ValidationException $e) {
                return collect($e->errors())->flatten()->first();
            }
        })();
        $rows = $fieldRows[$issue->project_id.':'.$type->id];

        return is_string($rows) ? $rows : null;
    }

    /** Whether $issue already holds the rows the change resolved to (checker() ran first). */
    private function sameField(Issue $issue, CustomField $field, \ArrayObject $fieldRows): bool
    {
        $norm = fn (array $r) => [isset($r['value_number']) ? CustomFieldService::number((string) $r['value_number']) : null, $r['value_text'] ?? null,
            isset($r['value_date']) ? substr((string) $r['value_date'], 0, 10) : null, isset($r['value_user_id']) ? (int) $r['value_user_id'] : null];
        $new = $fieldRows[$issue->project_id.':'.$issue->issue_type_id] ?? null;
        $old = $issue->fieldValues->where('custom_field_id', $field->id)->sortBy('seq')->map(fn ($v) => $v->getAttributes())->values()->all();

        return is_array($new) && array_map($norm, $new) === array_map($norm, $old);
    }

    /** 8-R8: an unknown or archived name refuses the issue with the project's valid list (the check an issue save makes; one it already holds never fails, 8-R5). */
    private function versionRefusal(Issue $issue, array $changes): ?string
    {
        foreach (self::VERSIONS as $field) {
            if ($add = $changes["{$field}_add"] ?? null) {
                try {
                    app(VersionService::class)->resolveIds($issue->project, $add, $issue, false, $field);
                } catch (ValidationException $e) {
                    return collect($e->errors())->flatten()->first();
                }
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: ?Status} why $changes can't apply in $project (or null), and the status it resolves to */
    private function projectRule(Project $project, array $changes): array
    {
        $status = null;
        if (isset($changes['status'])) {
            try {
                $status = $this->statuses->resolveFor($project, $changes['status']);
            } catch (ValidationException) {
                return ["{$project->key} has no status \"{$changes['status']}\".", null];
            }
        }
        if (isset($changes['sprint']) && ! $project->sprints()->where('state', '!=', SprintState::Completed)->where('name', $changes['sprint'])->exists()) {
            return ["{$project->key} has no open sprint \"{$changes['sprint']}\".", null];
        }
        $labels = collect($changes['labels_add'] ?? []);
        $have = $labels->isEmpty() ? collect() : $project->labels()->whereIn('name', $labels)->pluck('name')->map(Str::lower(...));
        if ($missing = $labels->first(fn ($n) => ! $have->contains(Str::lower(trim($n))))) {
            return ["{$project->key} has no label \"{$missing}\".", null];
        }
        // 5-R14: someone deactivated takes no new work (the batch Undo goes through IssueService, which lets it put them back).
        if (isset($changes['assignee']) && ! $project->activeMembers()->where('email', strtolower(trim($changes['assignee'])))->exists()) {
            $workspace = $project->loadMissing('workspace')->workspace;

            return [$workspace->hasDeactivated($changes['assignee']) ? "{$changes['assignee']} is deactivated in {$workspace->name}." : "{$changes['assignee']} isn't a member of {$project->key}.", null];
        }
        if (isset($changes['group'])) {
            try {
                $this->issues->resolveTeamId($project, $changes['group']);
            } catch (ValidationException $e) {
                return [collect($e->errors())->flatten()->first(), null];
            }
        }

        return [null, $status];
    }

    /** The live issues with these keys that $user can see, by key; the rest match nothing. */
    private function keyed(User $user, array $keys): Builder
    {
        $parsed = collect($keys)->map(fn ($k) => preg_match('/^([A-Za-z][A-Za-z0-9]{1,9})-(\d+)$/', trim((string) $k), $m) ? [strtoupper($m[1]), (int) $m[2]] : null)->filter()->groupBy(0);

        return $this->issues->sort(Issue::visibleTo($user)->where(fn ($w) => $parsed->isEmpty()
            ? $w->whereRaw('1 = 0')
            : $parsed->each(fn (Collection $nums, string $project) => $w->orWhere(fn ($o) => $o
                ->whereIn('issues.project_id', Project::where('key', $project)->select('id'))->whereIn('issues.number', $nums->pluck(1))))), null);
    }
}
