<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Spec 7.14 (7-R1, 7-R7): one send of one event to one webhook (the outbox row and the log line). Written only by WebhookService. */
#[Fillable(['webhook_id', 'event', 'payload', 'status', 'response_code', 'attempts', 'duration_ms', 'error', 'delivered_at'])]
class WebhookDelivery extends Model
{
    use HasUlids;

    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    protected function casts(): array
    {
        return ['payload' => 'array', 'response_code' => 'integer', 'attempts' => 'integer', 'duration_ms' => 'integer', 'delivered_at' => 'datetime'];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }
}
