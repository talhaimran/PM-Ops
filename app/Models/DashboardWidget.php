<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 10-R14: one widget; `settings` holds ids (project_id, saved_filter_id, version_id) as DashboardService::settings() stores them. */
#[Fillable(['dashboard_id', 'type', 'settings', 'x', 'y', 'w', 'h'])]
class DashboardWidget extends Model
{
    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(Dashboard::class);
    }
}
