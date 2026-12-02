<?php

namespace App\Models;

use App\Services\CurrentWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Spec 7.15 (5-R9): a workspace's user group ("Design", @design). Only people are members; GroupService writes it. */
#[Fillable(['name', 'handle'])]
class Group extends Model
{
    /** Route ids resolve only inside the current workspace: another workspace's id is a plain 404. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->where($field ?? $this->getRouteKeyName(), $value)
            ->where('workspace_id', app(CurrentWorkspace::class)->id() ?? 0)
            ->first();
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withPivot('role')->withTimestamps();
    }

    /** The groups on $project, each with its `role` there. */
    public function scopeVisibleIn(Builder $query, Project $project): void
    {
        $query->join('group_project', 'group_project.group_id', '=', 'groups.id')
            ->where('group_project.project_id', $project->id)
            ->select('groups.*', 'group_project.role');
    }
}
