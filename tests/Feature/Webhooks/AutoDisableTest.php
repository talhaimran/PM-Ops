<?php

use App\Enums\ProjectRole;
use App\Jobs\DeliverWebhook;
use App\Models\AuditLog;
use App\Models\InboxItem;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AiRequestGuard;
use App\Services\NotificationService;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Spec 7.14 (7-R10, Review Focus 3): repeated failures over 24 hours turn a webhook off once, with one notice per active project Admin.

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    config(['pm.webhook_failure_limit' => 3]);
    $this->ann = User::factory()->create(['name' => 'Ann Admin']);
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(), ProjectRole::Admin);
    $this->cat = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->hook = makeWebhook($this->project, $this->ann, ['events' => ['issue.created']])['webhook'];
    // One fake for the whole test (a later Http::fake can't replace an earlier stub); tests change the reply.
    $this->reply = 500;
    Http::fake(['hooks.example.com/*' => fn () => Http::response('', $this->reply)]);
    $this->fail = function (int $n) {
        $this->reply = 500;
        for ($i = 0; $i < $n; $i++) {
            makeIssue($this->project, $this->ann);
            try {
                app()->call([new DeliverWebhook(WebhookDelivery::latest('id')->first()->id), 'handle']);
            } catch (RuntimeException) {
            }
        }
    };
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('failures count up; a webhook younger than 24 hours stays on', function () {
    ($this->fail)(5);

    expect($this->hook->fresh())->failure_count->toBe(5)->active->toBeTrue();
});

test('at the limit with no delivery in 24 hours it turns off once: audit (system) and one notice per active project Admin', function () {
    $this->travel(25)->hours();
    ($this->fail)(4);

    expect($this->hook->fresh())->active->toBeFalse()->disabled_reason->toBe('failures');
    $log = AuditLog::where('action', 'webhook.disabled')->sole();
    expect($log->actor_type)->toBe('system')->and($log->metadata)->toMatchArray(['url_host' => 'hooks.example.com', 'failures' => 3, 'reason' => 'failures']);
    $notes = InboxItem::where('event', 'webhook_disabled')->orderBy('user_id')->get();
    $notes->load(['issue.project', 'actor', 'agent.owner']);
    expect($notes->pluck('user_id')->all())->toBe([$this->ann->id, $this->bob->id])
        ->and(NotificationService::describe($notes[0]))->toBe('Webhook to hooks.example.com was turned off after repeated failures in WEB.');
});

test('a delivery in the last 24 hours keeps it on, and a success resets the count', function () {
    $this->travel(25)->hours();
    $this->reply = 200;
    makeIssue($this->project, $this->ann);
    app()->call([new DeliverWebhook(WebhookDelivery::latest('id')->first()->id), 'handle']);
    ($this->fail)(5);
    expect($this->hook->fresh())->active->toBeTrue()->failure_count->toBe(5);

    $this->reply = 204;
    makeIssue($this->project, $this->ann);
    app()->call([new DeliverWebhook(WebhookDelivery::latest('id')->first()->id), 'handle']);
    expect($this->hook->fresh()->failure_count)->toBe(0);
});

test('two failing jobs racing past the limit disable it, audit and notify exactly once', function () {
    $this->travel(25)->hours();
    ($this->fail)(2);
    makeIssue($this->project, $this->ann);
    makeIssue($this->project, $this->ann);
    [$a, $b] = WebhookDelivery::where('status', 'pending')->where('attempts', 0)->orderBy('id')->pluck('id')->all();
    $nested = false;
    // Job B runs to the end while job A's request is in flight: both read the webhook as on.
    Http::fake(function () use ($b, &$nested) {
        if (! $nested) {
            $nested = true;
            try {
                app()->call([new DeliverWebhook($b), 'handle']);
            } catch (RuntimeException) {
            }
        }

        return Http::response('', 500);
    });

    expect(fn () => app()->call([new DeliverWebhook($a), 'handle']))->toThrow(RuntimeException::class);

    expect(AuditLog::where('action', 'webhook.disabled')->count())->toBe(1)
        ->and(InboxItem::where('event', 'webhook_disabled')->count())->toBe(2)
        ->and($this->hook->fresh()->failure_count)->toBe(4);
});

test('turning it back on resets the count; pending rows are not resent automatically', function () {
    $this->travel(25)->hours();
    ($this->fail)(3);
    Queue::fake();

    app(WebhookService::class)->update($this->hook->fresh(), $this->ann, ['active' => true]);

    expect($this->hook->fresh())->active->toBeTrue()->failure_count->toBe(0)->disabled_reason->toBeNull();
    Queue::assertNothingPushed();
});
