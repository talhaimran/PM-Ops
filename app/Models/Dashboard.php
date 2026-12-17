<?php

namespace App\Models;

use App\Enums\FilterVisibility;
use App\Services\CurrentWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 10-R13: a person's dashboard, private or shared with one project; written only by DashboardService. */
#[Fillable(['workspace_id', 'user_id', 'project_id', 'name', 'visibility'])]
class Dashboard extends Model
{
    protected $attributes = ['visibility' => 'private'];

    protected function casts(): array
    {
        return ['visibility' => FilterVisibility::class];
    }

    /** The SavedFilter::visibleTo rule: the viewer's own private ones, and shared ones in a project they can access (token scope included). */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->where('dashboards.workspace_id', app(CurrentWorkspace::class)->id() ?? 0)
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

    public function widgets(): HasMany
    {
        return $this->hasMany(DashboardWidget::class);
    }
}
