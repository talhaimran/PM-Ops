<?php

use App\Enums\Entitlement;
use App\Jobs\DeliverWebhook;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AiRequestGuard;
use App\Services\Entitlements;
use App\Services\WebhookService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Spec 7.14 (7-R7, Review Focus 3): signed sends of the stored payload, retried for 24 hours, and nothing sent after the webhook changes.

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->ann = User::factory()->create(['name' => 'Ann Admin']);
    $this->project = makeProject($this->ann, 'WEB');
    ['webhook' => $this->hook, 'secret' => $this->secret] = makeWebhook($this->project, $this->ann, ['events' => ['issue.created']]);
    makeIssue($this->project, $this->ann);
    $this->delivery = WebhookDelivery::sole();
});
afterEach(function () {
    AiRequestGuard::resolveUsing(null);
    Carbon::setTestNow();
});

/** Runs the job as the worker would on attempt $attempt; a failed send releases it with the backoff instead of throwing. */
function runDelivery(WebhookDelivery $delivery, int $attempt = 1): DeliverWebhook
{
    $job = (new DeliverWebhook($delivery->id))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

test('the stored payload is POSTed with the 7-R7 headers and a signature that verifies', function () {
    $this->freezeSecond();
    Http::fake(['hooks.example.com/*' => Http::response('ignored body', 200)]);

    runDelivery($this->delivery);

    Http::assertSent(function ($r) {
        $ts = $r->header('X-Pm-Timestamp')[0];

        return $r->url() === 'https://hooks.example.com/pm' && $r->method() === 'POST'
            && $r->header('X-Pm-Event') === ['issue.created']
            && $r->header('X-Pm-Delivery') === [$this->delivery->id]
            && $ts === (string) now()->timestamp
            && $r->header('X-Pm-Signature') === ['sha256='.hash_hmac('sha256', "{$ts}.{$r->body()}", $this->secret)]
            && $r->header('User-Agent') === ['PmOps-Webhooks']
            && $r->header('Content-Type') === ['application/json']
            && json_decode($r->body(), true) == $this->delivery->payload;
    });
    expect($this->delivery->fresh())->status->toBe('delivered')->response_code->toBe(200)->attempts->toBe(1)->error->toBeNull()
        ->delivered_at->not->toBeNull()->duration_ms->not->toBeNull()
        ->and(json_encode($this->delivery->fresh()->toArray()))->not->toContain('ignored body');
});

test('500, a timeout and a 302 are failures that retry; the redirect is not followed', function ($reply, string $error) {
    Http::fake(['hooks.example.com/*' => $reply, '127.0.0.1/*' => Http::response('', 200)]);

    runDelivery($this->delivery)->assertReleased(60)->assertNotFailed();

    expect($this->delivery->fresh())->status->toBe('pending')->attempts->toBe(1)->error->toBe($error);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '127.0.0.1'));
})->with([
    '500' => [fn () => Http::response('boom', 500), 'HTTP 500'],
    'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds'), 'Timed out'],
    '302' => [fn () => Http::response('', 302, ['Location' => 'http://127.0.0.1/']), 'HTTP 302'],
]);

test('backoff is 1, 5, 15, 60 minutes then hourly; retryUntil is 24 hours after the row was created, not the dispatch', function () {
    $this->travel(3)->hours();
    $job = new DeliverWebhook($this->delivery->id);

    expect($job->backoff())->toBe([60, 300, 900, 3600])
        ->and($job->retryUntil()->equalTo($this->delivery->created_at->copy()->addDay()))->toBeTrue();
});

test('a failed attempt is released with the backoff for its attempt (1, 5, 15, 60 minutes, then hourly), not thrown', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);

    foreach ([1 => 60, 2 => 300, 3 => 900, 4 => 3600, 9 => 3600] as $attempt => $delay) {
        runDelivery($this->delivery, $attempt)->assertReleased($delay);
    }
    expect($this->delivery->fresh())->status->toBe('pending')->attempts->toBe(5);
});

test('after 24 hours the row is failed and nothing is sent; failed() marks a pending row failed', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
    runDelivery($this->delivery)->assertReleased(60);

    Carbon::setTestNow(now()->addHours(25));
    runDelivery($this->delivery)->assertNotReleased();

    expect($this->delivery->fresh()->status)->toBe('failed');
    Http::assertSentCount(1);

    makeIssue($this->project, $this->ann);
    $other = WebhookDelivery::where('status', 'pending')->sole();
    (new DeliverWebhook($other->id))->failed(new RuntimeException('max attempts'));
    expect($other->fresh()->status)->toBe('failed');
});

test('a delivered row is not sent again', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 204)]);
    runDelivery($this->delivery);
    runDelivery($this->delivery);

    Http::assertSentCount(1);
});

test('no send after the webhook is deleted, turned off, the workspace suspended or the plan off: cancelled', function (Closure $change, bool $rowGone) {
    Http::fake();
    $change($this);

    runDelivery($this->delivery);

    Http::assertNothingSent();
    expect($rowGone ? WebhookDelivery::find($this->delivery->id) : $this->delivery->fresh()->status)->toBe($rowGone ? null : 'cancelled');
})->with([
    'deleted' => [fn ($t) => app(WebhookService::class)->delete($t->hook, $t->ann), true],
    'turned off' => [fn ($t) => app(WebhookService::class)->update($t->hook, $t->ann, ['active' => false]), false],
    'auto-disabled' => [fn ($t) => $t->hook->forceFill(['active' => false, 'disabled_reason' => 'failures'])->save(), false],
    'suspended' => [fn ($t) => $t->project->workspace->forceFill(['suspended_at' => now()])->save(), false],
    'plan off' => [fn ($t) => app(Entitlements::class)->set($t->project->workspace, Entitlement::Webhooks, false, 'plan'), false],
]);

test('a retry after the URL is edited and the secret rotated uses the new URL and secret', function () {
    app(WebhookService::class)->update($this->hook, $this->ann, ['url' => 'https://new.example.com/in']);
    $secret = app(WebhookService::class)->rotateSecret($this->hook->fresh(), $this->ann);
    Http::fake(['new.example.com/*' => Http::response('', 200)]);

    runDelivery($this->delivery);

    Http::assertSent(fn ($r) => $r->url() === 'https://new.example.com/in'
        && $r->header('X-Pm-Signature') === ['sha256='.hash_hmac('sha256', $r->header('X-Pm-Timestamp')[0].'.'.$r->body(), $secret)]);
});

test('the sweep re-queues pending rows no job tried after 10 minutes, once per 10 minutes, within 24 hours', function () {
    $service = app(WebhookService::class);
    expect($service->dispatchPending())->toBe(0);

    $this->travel(11)->minutes();
    expect($service->dispatchPending())->toBe(1)->and($service->dispatchPending())->toBe(0);
    Queue::assertPushed(DeliverWebhook::class, fn ($job) => $job->deliveryId === $this->delivery->id);

    $this->travel(25)->hours();
    expect($service->dispatchPending())->toBe(0);
});

test('a row never has two live jobs: the sweep after a queue outage is dropped while the first job holds its unique lock', function () {
    $service = app(WebhookService::class);
    $this->travel(11)->minutes();
    expect($service->dispatchPending())->toBe(1);
    $this->travel(11)->minutes();
    $service->dispatchPending();
    // PR 82 review: workers down past the old 30-minute lock, up to the end of the 24-hour window.
    $this->travel(40)->minutes();
    expect($service->dispatchPending())->toBe(1);
    $this->travel(22)->hours();
    expect($service->dispatchPending())->toBe(1);

    expect((new DeliverWebhook($this->delivery->id))->uniqueId())->toBe($this->delivery->id);
    Queue::assertPushed(DeliverWebhook::class, 1); // the one from when the row was made
});

test('the sweep skips a row whose first job already ran', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
    runDelivery($this->delivery);

    $this->travel(11)->minutes();
    expect(app(WebhookService::class)->dispatchPending())->toBe(0);
});
