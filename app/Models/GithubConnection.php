<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Spec 7.14 (7-R14): a repo connected to a project. Written only by GithubService; the token and secret never leave it after connect. */
#[Fillable(['project_id', 'repo', 'hook_id', 'token', 'webhook_secret', 'created_by', 'last_event_at'])]
class GithubConnection extends Model
{
    protected $hidden = ['token', 'webhook_secret'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'webhook_secret' => 'encrypted', 'last_event_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function devLinks(): HasMany
    {
        return $this->hasMany(DevLink::class);
    }

    /** The Payload URL to paste into GitHub's webhook settings. */
    public function webhookUrl(): string
    {
        return url("/github/webhook/{$this->hook_id}");
    }
}
