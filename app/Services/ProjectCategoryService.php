<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ProjectPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Spec 7.15 (5-R6): the only writer of project_categories and projects.category_id. Callers authorized manageCategories. */
class ProjectCategoryService
{
    public function __construct(private CurrentWorkspace $current, private AuditLogger $audit) {}

    public function create(string $name, User $actor): ProjectCategory
    {
        return DB::transaction(function () use ($name, $actor) {
            $workspace = $this->lockWorkspace();
            $category = new ProjectCategory(['name' => $name, 'position' => (int) ProjectCategory::where('workspace_id', $workspace->id)->max('position') + 1]);
            $category->workspace_id = $workspace->id;
            $category->save();
            $this->audit->log('category.created', $category, ['name' => $name], $workspace, $actor);

            return $category;
        });
    }

    public function rename(ProjectCategory $category, string $name, User $actor): void
    {
        if ($category->name === $name) {
            return;
        }
        $from = $category->name;
        $category->update(['name' => $name]);
        $this->audit->log('category.updated', $category, ['from' => $from, 'to' => $name], null, $actor);
    }

    /** One place up or down; the first going up and the last going down stay put. Positions are renumbered 1..n. */
    public function move(ProjectCategory $category, string $direction, User $actor): void
    {
        DB::transaction(function () use ($category, $direction, $actor) {
            $workspace = $this->lockWorkspace();
            $ids = ProjectCategory::where('workspace_id', $category->workspace_id)->orderBy('position')->orderBy('id')->pluck('id')->all();
            $at = array_search($category->id, $ids, true);
            $to = $direction === 'up' ? $at - 1 : $at + 1;
            if ($at === false || $to < 0 || $to >= count($ids)) {
                return;
            }
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            foreach ($ids as $i => $id) {
                ProjectCategory::whereKey($id)->update(['position' => $i + 1]);
            }
            $this->audit->log('category.updated', $category, ['field' => 'position', 'from' => $at + 1, 'to' => $to + 1], $workspace, $actor);
        });
    }

    /** Its projects become uncategorized (nullOnDelete). */
    public function delete(ProjectCategory $category, User $actor): void
    {
        DB::transaction(function () use ($category, $actor) {
            $category->delete();
            $this->audit->log('category.deleted', $category, ['name' => $category->name], null, $actor);
        });
    }

    public function assign(Project $project, ?ProjectCategory $category, User $actor): void
    {
        if ($category && $category->workspace_id !== $project->workspace_id) {
            throw ValidationException::withMessages(['category_id' => 'That category was not found.'])->status(404);
        }
        ProjectPolicy::ensureWritable($project);
        if ($project->category_id === $category?->id) {
            return;
        }
        $from = $project->category()->value('name');
        $project->forceFill(['category_id' => $category?->id])->save();
        $this->audit->log('project.category_changed', $project, ['from' => $from, 'to' => $category?->name], null, $actor);
    }

    /** Serializes position changes in a workspace. */
    private function lockWorkspace(): Workspace
    {
        return Workspace::whereKey($this->current->id())->lockForUpdate()->firstOrFail();
    }
}
