<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Spec 7.14 (7-R7): sends one webhook delivery. Carries only the row's id; WebhookService::deliver re-reads the row and the
 * webhook, so a retry uses the current URL and secret and sends nothing once the webhook is gone, off or paused by plan.
 */
class DeliverWebhook implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * One live job per delivery: the lock is held across release() and outlasts the 24-hour retry window (PR 82 review), so
     * the sweep can't start a second chain even when workers are down. Laravel frees it when the job ends or can't be pushed.
     */
    public int $uniqueFor = 90000;

    public function __construct(public string $deliveryId) {}

    public function uniqueId(): string
    {
        return $this->deliveryId;
    }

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
            // A failed send is expected (the row says why): released for the next try rather than thrown, so a dead endpoint
            // isn't reported on every attempt. retryUntil still ends it, then failed() marks the row.
            $backoff = $this->backoff();
            $this->release($backoff[min($this->attempts(), count($backoff)) - 1]);
        }
    }

    /** Out of retries (24 hours): the row is failed. */
    public function failed(?Throwable $e): void
    {
        WebhookDelivery::whereKey($this->deliveryId)->where('status', 'pending')->update(['status' => 'failed']);
    }
}
