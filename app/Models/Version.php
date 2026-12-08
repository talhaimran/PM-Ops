<?php

namespace App\Models;

use App\Enums\VersionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

// release_notes* are written by the release-notes publish (a later task), never mass-assigned from input.
#[Fillable(['project_id', 'name', 'description', 'start_date', 'release_date', 'status', 'released_at'])]
class Version extends Model
{
    protected function casts(): array
    {
        return [
            'status' => VersionStatus::class,
            'start_date' => 'date:Y-m-d',
            'release_date' => 'date:Y-m-d',
            'released_at' => 'datetime',
            'release_notes_published_at' => 'datetime',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Issues that list this version as a fix version. */
    public function fixIssues(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_fix_versions');
    }

    public function affectedIssues(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_affects_versions');
    }

    /** Not archived, unreleased first. */
    public function scopeUsable(Builder $query): void
    {
        $query->where('status', '!=', VersionStatus::Archived->value)
            ->orderByRaw('status = ? desc', [VersionStatus::Unreleased->value])->orderBy('name');
    }
}
