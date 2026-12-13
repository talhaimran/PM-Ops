<?php

namespace App\Services;

use App\Models\IssueType;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Spec 7.1 (9-R2, 9-R3): the workspace's issue types; every lookup stays inside one workspace. */
class IssueTypeService
{
    public function __construct(private AuditLogger $audit) {}

    /** 9-R2: every workspace has these (level order). */
    public const BUILT_IN = [
        ['key' => 'initiative', 'name' => 'Initiative', 'level' => 2, 'icon' => 'Flag', 'color' => 'sand'],
        ['key' => 'epic', 'name' => 'Epic', 'level' => 1, 'icon' => 'Zap', 'color' => 'amber'],
        ['key' => 'story', 'name' => 'Story', 'level' => 0, 'icon' => 'Bookmark', 'color' => 'cobalt'],
        ['key' => 'task', 'name' => 'Task', 'level' => 0, 'icon' => 'SquareCheck', 'color' => 'slate'],
        ['key' => 'bug', 'name' => 'Bug', 'level' => 0, 'icon' => 'Bug', 'color' => 'coral'],
        ['key' => 'subtask', 'name' => 'Sub-task', 'level' => -1, 'icon' => 'CornerDownRight', 'color' => 'sky'],
    ];

    /** 9-R4: the icons a type may use (IssueTypeIcon maps them). */
    public const ICONS = ['SquareCheck', 'Bookmark', 'Bug', 'Zap', 'CornerDownRight', 'Flag', 'FlaskConical', 'Siren', 'Target', 'Layers', 'Rocket', 'Lightbulb', 'Wrench', 'FileText', 'Shield', 'Star'];

    /** 9-R4: design system palette names, rendered tint-{color}. */
    public const COLORS = ['slate', 'sky', 'amber', 'cobalt', 'coral', 'teal', 'sand', 'good', 'bad'];

    /** Adds the built-ins $workspace lacks (by key); Workspace::created calls it. */
    public function seed(Workspace $workspace): void
    {
        $now = now();
        IssueType::insertOrIgnore(array_map(fn ($t) => [...$t, 'workspace_id' => $workspace->id, 'created_at' => $now, 'updated_at' => $now], self::BUILT_IN));
    }

    /** A type of $workspace by name or built-in key, any case; the error lists that workspace's names only. */
    public function resolve(Workspace $workspace, string $ref, string $field = 'type'): IssueType
    {
        $ref = trim($ref);
        // The columns' collation compares in any case.
        // In a transaction the rows read are share-locked until commit, so a delete of it (FOR UPDATE) waits for this write, then counts it.
        // Lock order: project and issue rows first, the type rows last; a type delete takes only type rows.
        $type = $this->inLockOrder($workspace->id)->reorder()->where(fn ($q) => $q->where('name', $ref)->orWhere('key', $ref))->orderByRaw('name = ? desc', [$ref])
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->first();

        return $type ?? throw ValidationException::withMessages([
            $field => "Unknown type \"{$ref}\". Types in this workspace: ".collect($this->options($workspace))->pluck('name')->implode(', ').'.',
        ]);
    }

    /**
     * 9-R3: the type a new issue gets without one: Task (else the first level 0 type) with no parent, else the first
     * type a level below the parent. A parent with no level below it gets the no-parent default; the level rule refuses it.
     * In a transaction the row is share-locked until commit (as `resolve` does), so a delete or level change of it waits for the create.
     */
    public function defaultFor(Workspace $workspace, ?int $parentLevel): IssueType
    {
        $at = fn (int $level) => $this->inLockOrder($workspace->id)->reorder()->level($level)->orderByRaw("`key` = 'task' desc")->orderBy('id')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->first();

        return ($parentLevel === null ? null : $at($parentLevel - 1)) ?? $at(0);
    }

    /** @return list<array{name: string, key: ?string, level: int, icon: string, color: string}> in level order */
    public function options(Workspace $workspace): array
    {
        return $workspace->issueTypes()->orderByDesc('level')->orderBy('id')->get(['name', 'key', 'level', 'icon', 'color'])
            ->map(fn (IssueType $t) => $t->only(['name', 'key', 'level', 'icon', 'color']))->all();
    }

    /** 9-R5: Settings → Issue types, people only. Name, icon, colour and level at any level. */
    public function create(Workspace $workspace, User $actor, array $data): IssueType
    {
        $data['name'] = $this->cleanName($workspace, $data['name']);

        return DB::transaction(function () use ($workspace, $actor, $data) {
            $type = $this->guardDuplicate(fn () => $workspace->issueTypes()->create($data), $workspace, $data['name']);
            $this->audit->log('issue_type.created', $type, $type->only(['name', 'level', 'icon', 'color']), $workspace, $actor);

            return $type;
        });
    }

    /**
     * Rename, re-icon and recolour freely; a level change only while no issue (soft-deleted included) uses the type.
     * All the workspace's types are locked in id order (`lockSiblings`), so two changes can't both leave a level empty.
     * The transaction retries (3 attempts) when it is the deadlock victim; its closure writes only inside it (rows and audit row), so a re-run is safe.
     */
    public function update(IssueType $type, User $actor, array $data): IssueType
    {
        $workspace = Workspace::findOrFail($type->workspace_id);
        if (isset($data['name'])) {
            $data['name'] = $this->cleanName($workspace, $data['name'], $type);
        }

        return DB::transaction(function () use ($type, $actor, $data, $workspace) {
            $fresh = $this->lockSiblings($type);
            $changes = array_filter(array_intersect_key($data, array_flip(['name', 'icon', 'color', 'level'])), fn ($v, $k) => $fresh->{$k} !== $v, ARRAY_FILTER_USE_BOTH);
            if (! $changes) {
                return $fresh;
            }
            if (array_key_exists('level', $changes)) {
                $this->ensureUnused($fresh);
                $this->ensureLevelKept($fresh);
            }
            $before = array_intersect_key($fresh->only(array_keys($changes)), $changes);
            $this->guardDuplicate(fn () => $fresh->update($changes), $workspace, $changes['name'] ?? $fresh->name);
            $this->audit->log('issue_type.updated', $fresh, ['before' => $before, 'after' => $changes], $workspace, $actor);

            return $fresh;
        }, 3);
    }

    /** Only while no issue (soft-deleted included) uses it and its level keeps another type; `issue_type_id`'s FK is the backstop. */
    public function delete(IssueType $type, User $actor): void
    {
        $workspace = Workspace::findOrFail($type->workspace_id);
        DB::transaction(function () use ($type, $actor, $workspace) {
            $fresh = $this->lockSiblings($type);
            $this->ensureUnused($fresh);
            $this->ensureLevelKept($fresh);
            $fresh->delete();
            $this->audit->log('issue_type.deleted', $fresh, $fresh->only(['name', 'level', 'icon', 'color']), $workspace, $actor);
        }, 3);
    }

    /** A type of $workspace by id; another workspace's id is the same 404 as a missing one and lists this workspace's names only. */
    public function find(Workspace $workspace, int $id): IssueType
    {
        return $workspace->issueTypes()->find($id) ?? throw ValidationException::withMessages([
            'type' => 'Unknown type. Types in this workspace: '.collect($this->options($workspace))->pluck('name')->implode(', ').'.',
        ])->status(404);
    }

    /** @return array<int, int> issues per type id, soft-deleted ones included */
    public function usage(Workspace $workspace): array
    {
        return DB::table('issues')->join('issue_types', 'issue_types.id', '=', 'issues.issue_type_id')->where('issue_types.workspace_id', $workspace->id)
            ->groupBy('issues.issue_type_id')->selectRaw('issues.issue_type_id, count(*) as n')->pluck('n', 'issue_type_id')->map(fn ($n) => (int) $n)->all();
    }

    private function cleanName(Workspace $workspace, string $name, ?IssueType $except = null): string
    {
        $name = trim($name);
        // The column's collation compares in any case.
        if ($workspace->issueTypes()->where('name', $name)->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists()) {
            throw $this->duplicate($workspace, $name);
        }
        // `resolve` prefers a name over a key, so a name equal to another type's key would take that key's input over.
        if ($taken = $workspace->issueTypes()->where('key', $name)->when($except, fn ($q) => $q->whereKeyNot($except->id))->first()) {
            throw ValidationException::withMessages(['name' => "\"{$name}\" is the key of the built-in type {$taken->name}. Pick another name."]);
        }

        return $name;
    }

    private function duplicate(Workspace $workspace, string $name): ValidationException
    {
        return ValidationException::withMessages(['name' => "A type named \"{$name}\" already exists. Types in this workspace: ".collect($this->options($workspace))->pluck('name')->implode(', ').'.']);
    }

    /** A concurrent writer of the same name loses to the unique index. */
    private function guardDuplicate(callable $write, Workspace $workspace, string $name): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate($workspace, $name);
        }
    }

    /**
     * Locks the workspace's types in lock order (FOR UPDATE: waits for any creator holding one with a share lock, see
     * `resolve`) and returns this one, fresh. It must be the transaction's first read: the snapshot then starts after
     * the locks are granted, so the usage count below sees what a creator committed meanwhile. No issue row is locked
     * here, so a deleter takes only type rows and cannot close a cycle with a save that holds an issue and wants a type.
     */
    private function lockSiblings(IssueType $type): IssueType
    {
        $all = $this->inLockOrder($type->workspace_id)->lockForUpdate()->get();

        return $all->firstWhere('id', $type->id)
            ?? throw ValidationException::withMessages(['type' => "{$type->name} no longer exists."])->status(404);
    }

    /**
     * Every locking read of types goes through this (PR 92 review). It reads, and so locks, all of the workspace's
     * type rows in the order the index scan meets them, whatever the ORDER BY. MySQL picks PRIMARY or an index by its
     * statistics, so the index is forced: (workspace_id, key) never changes order (keys are fixed, custom types have
     * none and follow by id), and the scan stays inside the workspace. So a save resolving several types holds them all
     * after its first lookup, in the order a type edit takes them, and the two can't deadlock.
     */
    private function inLockOrder(int $workspaceId): Builder
    {
        return IssueType::query()->forceIndex('issue_types_workspace_id_key_unique')->where('workspace_id', $workspaceId)->orderBy('key')->orderBy('id');
    }

    private function ensureUnused(IssueType $type): void
    {
        $issues = DB::table('issues')->where('issue_type_id', $type->id)->count();
        $issues && throw ValidationException::withMessages(['type' => "{$type->name} is used by {$issues} ".str('issue')->plural($issues).'. Rename it instead, or move those issues to another type first.']);
    }

    /** 9-R5: a workspace keeps one level 0 and one level −1 type (the caller holds the level's locks). */
    private function ensureLevelKept(IssueType $type): void
    {
        if (in_array($type->level, [0, -1], true) && IssueType::where('workspace_id', $type->workspace_id)->where('level', $type->level)->whereKeyNot($type->id)->doesntExist()) {
            throw ValidationException::withMessages(['type' => 'This is the last level '.str_replace('-', '−', (string) $type->level).' type.']);
        }
    }
}
