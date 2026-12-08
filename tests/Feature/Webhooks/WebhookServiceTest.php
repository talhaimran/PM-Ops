<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Exceptions\PlanLimitReached;
use App\Jobs\DeliverWebhook;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\AiRequestGuard;
use App\Services\Entitlements;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// Spec 7.14 (7-R1, 7-R3, 7-R8, 7-R9, 7-R11..R13): webhook writes, plan gate, limits, test event, Resend, retention.

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->project = makeProject($this->ann, 'WEB');
    $this->ws = $this->project->workspace;
    $this->hooks = app(WebhookService::class);
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

function webhookError(Closure $call): string
{
    try {
        $call();
    } catch (ValidationException $e) {
        return $e->getMessage();
    }

    return 'saved';
}

test('create returns a whsec_ secret once, stores it encrypted and hidden, and audits without it', function () {
    ['webhook' => $hook, 'secret' => $secret] = makeWebhook($this->project, $this->ann, ['url' => 'https://hooks.example.com/pm?token=abc', 'events' => ['issue.created']]);

    expect($secret)->toStartWith('whsec_')->and(strlen($secret))->toBeGreaterThan(40)
        ->and($hook->fresh()->secret)->toBe($secret)
        ->and(DB::table('webhooks')->value('secret'))->not->toContain($secret)
        ->and($hook->fresh()->toArray())->not->toHaveKey('secret')
        ->and($hook->fresh())->active->toBeTrue()->failure_count->toBe(0)->created_by->toBe($this->ann->id);

    $log = AuditLog::where('action', 'webhook.created')->sole();
    expect($log->metadata)->toMatchArray(['url' => 'https://hooks.example.com/pm', 'events' => ['issue.created'], 'filtered' => false, 'project' => 'WEB'])
        ->and(json_encode($log->toArray()))->not->toContain($secret)->not->toContain('token=abc');
});

test('Free (webhooks=false) refuses create with the boolean plan message and saves nothing', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::Webhooks, false, 'plan');

    expect(fn () => makeWebhook($this->project, $this->ann))->toThrow(PlanLimitReached::class, "Your plan doesn't include webhooks. Upgrade to use them.");
    expect(Webhook::count())->toBe(0)
        ->and(AuditLog::where('action', 'plan_limit.reached')->sole()->metadata['limit'])->toBe('webhooks');
});

test('the 21st webhook on a project is a 422 naming the limit', function () {
    config(['pm.webhooks_per_project' => 2]);
    makeWebhook($this->project, $this->ann);
    makeWebhook($this->project, $this->ann);

    try {
        makeWebhook($this->project, $this->ann);
        $this->fail('saved');
    } catch (ValidationException $e) {
        expect($e->status)->toBe(422)->and($e->getMessage())->toContain('2 webhooks');
    }
    expect(Webhook::count())->toBe(2)->and(config('pm.webhooks_per_project'))->toBe(2);
});

test('the default limit is 20 per project and 10 failures before auto-disable', function () {
    expect(require base_path('config/pm.php'))->toMatchArray(['webhooks_per_project' => 20, 'webhook_failure_limit' => 10]);
});

test('events: at least one, only known names, and ping is not subscribable', function ($events) {
    expect(webhookError(fn () => makeWebhook($this->project, $this->ann, ['events' => $events])))->toContain('issue.created');
})->with([[[]], [['issue.created', 'nope']], [['ping']]]);

test('a filter with viewer-relative fields is refused with the allowed list', function ($filter) {
    $message = webhookError(fn () => makeWebhook($this->project, $this->ann, ['filter' => $filter]));

    expect($message)->toContain("can't use")->toContain('type')->toContain('priority');
})->with([[['assignee' => ['me']]], [['watching' => 'true']], [['watcher' => ['ann@example.com']]], [['mentioned' => ['ann@example.com']]], [['changed_by_agent' => 'true']], [['by_agent' => ['Bot']]], [['q' => 'login']]]);

test('a simple filter is normalized and stored with the saved filter name', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann, ['filter' => ['type' => 'bug'], 'filter_name' => 'Bugs only']);

    expect($hook->fresh()->filter)->toEqual(['type' => ['bug']])->and($hook->fresh()->filter_name)->toBe('Bugs only')
        ->and(AuditLog::where('action', 'webhook.created')->sole()->metadata['filtered'])->toBeTrue();
});

test('update audits before and after, takes the saver as created_by, and turning it on clears the failures', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann, ['events' => ['issue.created']]);
    $bob = addMember($this->project, User::factory()->create(), ProjectRole::Admin);
    $hook->forceFill(['active' => false, 'disabled_reason' => 'failures', 'failure_count' => 12])->save();

    $this->hooks->update($hook, $bob, ['url' => 'https://other.example.com/in', 'events' => ['issue.created', 'issue.moved'], 'active' => true]);

    expect($hook->fresh())->active->toBeTrue()->disabled_reason->toBeNull()->failure_count->toBe(0)->created_by->toBe($bob->id)->url->toBe('https://other.example.com/in');
    $log = AuditLog::where('action', 'webhook.updated')->sole();
    expect($log->metadata['before'])->toMatchArray(['url' => 'https://hooks.example.com/pm', 'events' => ['issue.created'], 'active' => false])
        ->and($log->metadata['after'])->toMatchArray(['url' => 'https://other.example.com/in', 'events' => ['issue.created', 'issue.moved'], 'active' => true]);
});

test('update, rotate and delete lock the workspace row before the webhook row (workspace, then webhook) and still audit', function (string $call, string $action) {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    DB::enableQueryLog();

    match ($call) {
        'update' => $this->hooks->update($hook, $this->ann, ['url' => 'https://other.example.com/in']),
        'rotate' => $this->hooks->rotateSecret($hook, $this->ann),
        'delete' => $this->hooks->delete($hook, $this->ann),
    };

    $queries = collect(DB::getQueryLog())->pluck('query')->values();
    $workspaceLock = $queries->search(fn ($q) => str_contains($q, 'from `workspaces`') && str_contains($q, 'for update'));
    $webhookWrite = $queries->search(fn ($q) => preg_match('/^(update|delete from) `webhooks`/', $q));
    expect($workspaceLock)->not->toBeFalse()->and($webhookWrite)->not->toBeFalse()->and($workspaceLock)->toBeLessThan($webhookWrite)
        ->and(AuditLog::where('action', $action)->count())->toBe(1);
})->with([['update', 'webhook.updated'], ['rotate', 'webhook.secret_rotated'], ['delete', 'webhook.deleted']]);

test('update and enable are refused on Free', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    app(Entitlements::class)->set($this->ws, Entitlement::Webhooks, false, 'plan');

    expect(fn () => $this->hooks->update($hook, $this->ann, ['active' => true]))->toThrow(PlanLimitReached::class);
});

test('delete audits and removes the delivery log', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    makeIssue($this->project, $this->ann);
    expect(WebhookDelivery::count())->toBe(1);

    $this->hooks->delete($hook, $this->ann);

    expect(Webhook::count())->toBe(0)->and(WebhookDelivery::count())->toBe(0)
        ->and(AuditLog::where('action', 'webhook.deleted')->sole()->metadata)->toMatchArray(['url' => 'https://hooks.example.com/pm', 'project' => 'WEB']);
});

test('rotateSecret returns a new secret, applies it at once and audits without it', function () {
    ['webhook' => $hook, 'secret' => $old] = makeWebhook($this->project, $this->ann);

    $new = $this->hooks->rotateSecret($hook, $this->ann);

    expect($new)->toStartWith('whsec_')->not->toBe($old)->and($hook->fresh()->secret)->toBe($new);
    $log = AuditLog::where('action', 'webhook.secret_rotated')->sole();
    expect(json_encode($log->toArray()))->not->toContain($new)->not->toContain($old);
});

test('send test event: one synchronous ping, stored with its result, never retried', function () {
    ['webhook' => $hook, 'secret' => $secret] = makeWebhook($this->project, $this->ann);
    $reply = 204;
    Http::fake(['hooks.example.com/*' => function () use (&$reply) {
        return Http::response('', $reply);
    }]);

    $delivery = $this->hooks->sendTest($hook, $this->ann);

    expect($delivery->event)->toBe('ping')->and($delivery->status)->toBe('delivered')->and($delivery->response_code)->toBe(204)
        ->and($delivery->attempts)->toBe(1)->and($delivery->payload['event'])->toBe('ping')->and($delivery->payload['project'])->toBe(['key' => 'WEB', 'name' => 'Website']);
    Http::assertSent(fn ($r) => $r->header('X-Pm-Event') === ['ping']
        && $r->header('X-Pm-Signature') === ['sha256='.hash_hmac('sha256', $r->header('X-Pm-Timestamp')[0].'.'.$r->body(), $secret)]);
    Queue::assertNothingPushed();

    $reply = 500;
    $failed = $this->hooks->sendTest($hook, $this->ann);
    expect($failed->status)->toBe('failed')->and($failed->error)->toBe('HTTP 500');
    Queue::assertNothingPushed();
});

test('send test event is refused on Free', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    app(Entitlements::class)->set($this->ws, Entitlement::Webhooks, false, 'plan');

    expect(fn () => $this->hooks->sendTest($hook, $this->ann))->toThrow(PlanLimitReached::class);
    Http::assertNothingSent();
});

test('Resend makes a new row with the same payload and queues it; refused when off or on Free', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    makeIssue($this->project, $this->ann);
    $first = WebhookDelivery::sole();
    $first->forceFill(['status' => 'failed', 'attempts' => 3])->save();

    $again = $this->hooks->resend($first, $this->ann);

    expect($again->id)->not->toBe($first->id)->and($again->payload)->toEqual($first->payload)->and($again->status)->toBe('pending')->and($again->attempts)->toBe(0)
        ->and($first->fresh()->status)->toBe('failed');
    Queue::assertPushed(DeliverWebhook::class, fn ($job) => $job->deliveryId === $again->id);

    $hook->forceFill(['active' => false])->save();
    expect(webhookError(fn () => $this->hooks->resend($first, $this->ann)))->toContain('Turn the webhook on');

    $hook->forceFill(['active' => true])->save();
    app(Entitlements::class)->set($this->ws, Entitlement::Webhooks, false, 'plan');
    expect(fn () => $this->hooks->resend($first, $this->ann))->toThrow(PlanLimitReached::class);
    expect(WebhookDelivery::count())->toBe(2);
});

test('Resend copies the stored JSON, so an empty changes object stays {}', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    Http::fake(['hooks.example.com/*' => Http::response('', 500)]);
    $ping = $this->hooks->sendTest($hook, $this->ann);

    $again = $this->hooks->resend($ping, $this->ann);

    $raw = fn ($d) => WebhookDelivery::whereKey($d->id)->toBase()->value('payload');
    expect(str_replace(' ', '', $raw($again)))->toContain('"changes":{}')
        ->and(json_decode($raw($again)))->toEqual(json_decode($raw($ping)));
});

test('deliveries older than 30 days are purged', function () {
    makeWebhook($this->project, $this->ann);
    $this->travelTo(now()->subDays(31));
    makeIssue($this->project, $this->ann);
    $this->travelBack();
    makeIssue($this->project, $this->ann);
    expect(WebhookDelivery::count())->toBe(2);

    Artisan::call('webhooks:purge-deliveries');

    expect(WebhookDelivery::count())->toBe(1)->and(WebhookDelivery::sole()->created_at->isToday())->toBeTrue();
});
