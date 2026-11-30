<?php

namespace App\Models;

use App\Enums\FilterVisibility;
use App\Services\CurrentWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Step 4 (4-R11): `filter` is FilterService::normalize()'s canonical shape. */
#[Fillable(['workspace_id', 'user_id', 'project_id', 'name', 'filter', 'visibility'])]
class SavedFilter extends Model
{
    protected function casts(): array
    {
        return ['filter' => 'array', 'visibility' => FilterVisibility::class];
    }

    /** 4-R14: the viewer's own private filters, and shared ones in a project they can access (token scope included). */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->where('saved_filters.workspace_id', app(CurrentWorkspace::class)->id() ?? 0)
            ->where(fn ($q) => $q->where(fn ($own) => $own->where('visibility', FilterVisibility::Private)->where('user_id', $viewer->id))
                ->orWhere(fn ($shared) => $shared->where('visibility', FilterVisibility::Project)
                    ->whereIn('project_id', $viewer->accessibleProjects()->select('projects.id'))));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function stars(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'saved_filter_stars')->withTimestamps();
    }
}
