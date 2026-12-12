<?php

namespace App\Services;

use App\Models\IssueType;
use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

/** Spec 7.1 (9-R2, 9-R3): the workspace's issue types; every lookup stays inside one workspace. */
class IssueTypeService
{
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
        $type = $workspace->issueTypes()->where(fn ($q) => $q->where('name', $ref)->orWhere('key', $ref))->orderByRaw('name = ? desc', [$ref])->first();

        return $type ?? throw ValidationException::withMessages([
            $field => "Unknown type \"{$ref}\". Types in this workspace: ".collect($this->options($workspace))->pluck('name')->implode(', ').'.',
        ]);
    }

    /**
     * 9-R3: the type a new issue gets without one: Task (else the first level 0 type) with no parent, else the first
     * type a level below the parent. A parent with no level below it gets the no-parent default; the level rule refuses it.
     */
    public function defaultFor(Workspace $workspace, ?int $parentLevel): IssueType
    {
        $at = fn (int $level) => $workspace->issueTypes()->level($level)->orderByRaw("`key` = 'task' desc")->orderBy('id')->first();

        return ($parentLevel === null ? null : $at($parentLevel - 1)) ?? $at(0);
    }

    /** @return list<array{name: string, key: ?string, level: int, icon: string, color: string}> in level order */
    public function options(Workspace $workspace): array
    {
        return $workspace->issueTypes()->orderByDesc('level')->orderBy('id')->get(['name', 'key', 'level', 'icon', 'color'])
            ->map(fn (IssueType $t) => $t->only(['name', 'key', 'level', 'icon', 'color']))->all();
    }
}
