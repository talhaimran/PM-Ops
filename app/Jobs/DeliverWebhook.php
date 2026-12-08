<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

/**
 * Spec 7.14 (7-R7): sends one webhook delivery. Carries only the row's id; WebhookService::deliver re-reads the row and the
 * webhook, so a retry uses the current URL and secret and sends nothing once the webhook is gone, off or paused by plan.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $deliveryId) {}

    /** 1, 5, 15, 60 minutes, then hourly (the last value repeats). */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    /** R-P2: 24 hours after the row was made, so the sweep re-queuing it never extends the window. */
    public function retryUntil(): \DateTimeInterface
    {
        return (WebhookDelivery::find($this->deliveryId)?->created_at ?? now())->copy()->addDay();
    }

    public function handle(WebhookService $webhooks): void
    {
        if (! $webhooks->deliver($this->deliveryId)) {
            // The row's error is a class of failure only: never the URL, the secret or the response.
            throw new RuntimeException("Webhook delivery {$this->deliveryId} failed: ".WebhookDelivery::whereKey($this->deliveryId)->value('error'));
        }
    }

    /** Out of retries (24 hours): the row is failed. */
    public function failed(?Throwable $e): void
    {
        WebhookDelivery::whereKey($this->deliveryId)->where('status', 'pending')->update(['status' => 'failed']);
    }
}
