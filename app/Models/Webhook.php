<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Spec 7.14 (7-R1): a project's outgoing webhook. Written only by WebhookService; the secret never leaves it after create/rotate. */
#[Fillable(['project_id', 'url', 'events', 'filter', 'filter_name', 'secret', 'active', 'disabled_reason', 'failure_count', 'created_by'])]
class Webhook extends Model
{
    /** 7-R4: the events a webhook can subscribe to (`ping` is the test event only). */
    public const EVENTS = [
        'issue.created', 'issue.updated', 'issue.moved', 'issue.resolved', 'issue.reopened', 'issue.deleted', 'issue.restored',
        'comment.added', 'comment.edited', 'comment.deleted', 'link.added', 'link.removed', 'attachment.added',
        'sprint.started', 'sprint.completed', 'version.released',
    ];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'events' => 'array', 'filter' => 'array', 'secret' => 'encrypted', 'active' => 'boolean', 'failure_count' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /** "https://hooks.example.com/in": scheme, host, port and path, never the login or query (receivers put tokens there). */
    public function shownUrl(): string
    {
        $u = parse_url($this->url);

        return ($u['scheme'] ?? 'https').'://'.($u['host'] ?? '').(isset($u['port']) ? ':'.$u['port'] : '').($u['path'] ?? '');
    }

    public function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }
}
