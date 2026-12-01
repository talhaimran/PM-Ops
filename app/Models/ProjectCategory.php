<?php

namespace App\Models;

use App\Services\CurrentWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Spec 7.15 (5-R6): a workspace's label for grouping projects in the sidebar. */
#[Fillable(['name', 'position'])]
class ProjectCategory extends Model
{
    /** Route ids resolve only inside the current workspace: another workspace's id is a plain 404. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->where($field ?? $this->getRouteKeyName(), $value)
            ->where('workspace_id', app(CurrentWorkspace::class)->id() ?? 0)
            ->first();
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'category_id');
    }
}
