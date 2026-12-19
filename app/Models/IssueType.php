<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Spec 7.1 (9-R1): a workspace's issue type. `key` names a built-in (null for custom ones); level −1..2. */
#[Fillable(['workspace_id', 'key', 'name', 'icon', 'color', 'level'])]
class IssueType extends Model
{
    protected function casts(): array
    {
        return ['level' => 'integer'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    /** 11-R9: its fields in order (archived ones included). */
    public function fields(): HasMany
    {
        return $this->hasMany(IssueTypeField::class)->orderBy('position');
    }

    public function scopeLevel(Builder $query, int $level): void
    {
        $query->where('level', $level);
    }
}
