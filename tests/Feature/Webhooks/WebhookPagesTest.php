<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\InboxItem;
use App\Models\SavedFilter;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\AiRequestGuard;
use App\Services\Entitlements;
use App\Services\NotificationService;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Spec 7.14 (7-R20): the webhook settings pages, delivery log, test event and Resend. Web only, for people who manage the project.

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->project = makeProject($this->ann, 'WEB');
    $this->member = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->viewer = addMember($this->project, User::factory()->create(), ProjectRole::Viewer);
    $this->base = w('/projects/WEB/webhooks');
    $this->props = fn ($response) => $response->viewData('page')['props'];
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('a project Admin lists webhooks without any secret', function () {
    ['webhook' => $hook, 'secret' => $secret] = makeWebhook($this->project, $this->ann, ['events' => ['issue.created'], 'filter' => ['type' => ['bug']], 'filter_name' => 'Bugs']);

    $response = $this->actingAs($this->ann)->get($this->base)->assertOk();
    $props = ($this->props)($response);

    expect($response->viewData('page')['component'])->toBe('Projects/Webhooks')
        ->and($props['webhooks'])->toHaveCount(1)
        ->and($props['webhooks'][0])->toMatchArray(['id' => $hook->id, 'url' => 'https://hooks.example.com/pm', 'events' => ['issue.created'], 'active' => true, 'filter_name' => 'Bugs'])
        ->and($props['events'])->toBe(Webhook::EVENTS)
        ->and($props['paused'])->toBeFalse()
        ->and(json_encode($props))->not->toContain($secret)->not->toContain('whsec_');
});

test('a Member, a Viewer, an agent token and an archived project are refused every route', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    $delivery = $hook->deliveries()->create(['event' => 'ping', 'payload' => ['x' => 1]]);
    $routes = [
        ['get', $this->base, []], ['post', $this->base, ['url' => 'https://hooks.example.com/x', 'events' => ['issue.created']]],
        ['patch', "{$this->base}/{$hook->id}", ['active' => false]], ['delete', "{$this->base}/{$hook->id}", []],
        ['post', "{$this->base}/{$hook->id}/rotate", []], ['post', "{$this->base}/{$hook->id}/test", []],
        ['get', "{$this->base}/{$hook->id}/deliveries", []], ['post', "{$this->base}/{$hook->id}/deliveries/{$delivery->id}/resend", []],
    ];
    $before = [Webhook::count(), $hook->fresh()->active, WebhookDelivery::count()];
    $attempt = function (User $user) use ($routes) {
        foreach ($routes as [$method, $uri, $data]) {
            $this->actingAs($user)->{$method}($uri, $data)->assertForbidden();
        }
    };

    $attempt($this->member);
    $attempt($this->viewer);
    $attempt(apiAs($this->ann));
    expect([Webhook::count(), $hook->fresh()->active, WebhookDelivery::count()])->toBe($before);

    // Archived: even the Admin is refused (reads and writes).
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->project->forceFill(['archived_at' => now()])->save();
    $attempt($this->ann->withAccessToken(null));
    expect([Webhook::count(), $hook->fresh()->active, WebhookDelivery::count()])->toBe($before);
});

test('create shows the secret only in that response, never in a later page prop', function () {
    $response = $this->actingAs($this->ann)->post($this->base, ['url' => 'https://hooks.example.com/in?t=1', 'events' => ['issue.created', 'comment.added']])->assertRedirect();
    $hook = Webhook::sole();

    $shown = ($this->props)($this->actingAs($this->ann)->get($response->headers->get('Location')))['flash']['secret'];
    expect($shown['value'])->toBe($hook->secret)->toStartWith('whsec_')->and($shown['url'])->toBe('https://hooks.example.com/in')
        ->and($hook->events)->toBe(['issue.created', 'comment.added']);

    $later = $this->actingAs($this->ann)->get($this->base)->assertOk();
    expect(json_encode(($this->props)($later)))->not->toContain($hook->secret);
    expect(AuditLog::where('action', 'webhook.created')->sole()->metadata)->not->toHaveKey('secret');
});

test('URL, events and filter errors from the service come back on the field', function () {
    $post = fn (array $data) => $this->actingAs($this->ann)->from($this->base)->post($this->base, ['url' => 'https://hooks.example.com/x', 'events' => ['issue.created'], ...$data]);

    $post(['url' => 'http://hooks.example.com/x'])->assertRedirect($this->base)->assertSessionHasErrors('url');
    $post(['url' => 'https://user:pw@hooks.example.com/x'])->assertSessionHasErrors('url');
    $post(['events' => []])->assertSessionHasErrors('events');
    $post(['events' => ['issue.nope']])->assertSessionHasErrors('events');
    $post(['filter' => ['watcher' => ['me']]])->assertSessionHasErrors('filter');
    expect(Webhook::count())->toBe(0);
});

test('edit changes events, URL and filter; a saved filter is copied with its name; turning off and on resets failures', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann, ['events' => ['issue.created']]);
    $url = "{$this->base}/{$hook->id}";

    $this->actingAs($this->ann)->patch($url, ['url' => 'https://hooks.example.com/new', 'events' => ['issue.moved'], 'filter' => ['type' => ['bug']], 'filter_name' => 'Bugs'])->assertRedirect();
    expect($hook->fresh())->url->toBe('https://hooks.example.com/new')->events->toBe(['issue.moved'])->filter->toBe(['type' => ['bug']])->filter_name->toBe('Bugs');

    $this->actingAs($this->ann)->patch($url, ['filter' => null])->assertRedirect();
    expect($hook->fresh())->filter->toBeNull()->filter_name->toBeNull();

    $this->actingAs($this->ann)->patch($url, ['active' => false]);
    $hook->forceFill(['failure_count' => 7, 'disabled_reason' => 'failures'])->save();
    expect($hook->fresh()->active)->toBeFalse();
    $this->actingAs($this->ann)->patch($url, ['active' => true]);
    expect($hook->fresh())->active->toBeTrue()->failure_count->toBe(0)->disabled_reason->toBeNull();
});

test('the page offers the saved filters this person can see in the project, and no one else\'s private ones', function () {
    $mine = SavedFilter::create(['workspace_id' => $this->project->workspace_id, 'user_id' => $this->ann->id, 'name' => 'Mine', 'filter' => ['type' => ['bug']], 'visibility' => 'private']);
    SavedFilter::create(['workspace_id' => $this->project->workspace_id, 'user_id' => $this->member->id, 'name' => 'Theirs', 'filter' => ['type' => ['task']], 'visibility' => 'private']);

    $props = ($this->props)($this->actingAs($this->ann)->get($this->base));

    expect(collect($props['saved_filters'])->pluck('name')->all())->toBe(['Mine'])
        ->and($props['excluded'])->toEqual([...WebhookService::VIEWER_FIELDS, 'project', 'me'])
        ->and($props['filter_options'])->toHaveKeys(['types', 'statuses'])
        ->and($mine->id)->toBe($props['saved_filters'][0]['id']);
});

test('rotate shows the new secret once and the old one stops signing', function () {
    ['webhook' => $hook, 'secret' => $old] = makeWebhook($this->project, $this->ann);

    $response = $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/rotate")->assertRedirect();
    $shown = ($this->props)($this->actingAs($this->ann)->get($response->headers->get('Location')))['flash']['secret'];

    expect($shown['value'])->toBe($hook->fresh()->secret)->not->toBe($old);
    expect(json_encode(($this->props)($this->actingAs($this->ann)->get($this->base))))->not->toContain($shown['value'])->and(AuditLog::where('action', 'webhook.secret_rotated')->count())->toBe(1);
});

test('the list says when the secret was last rotated', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    expect(($this->props)($this->actingAs($this->ann)->get($this->base))['webhooks'][0]['rotated_at'])->toBeNull();

    $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/rotate");

    expect(($this->props)($this->actingAs($this->ann)->get($this->base))['webhooks'][0]['rotated_at'])->not->toBeNull();
});

test('delete removes the webhook and its log; another project\'s webhook is a 404', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    $hook->deliveries()->create(['event' => 'ping', 'payload' => ['x' => 1]]);
    $other = makeProject($this->ann, 'OPS');
    $theirs = makeWebhook($other, $this->ann)['webhook'];

    $this->actingAs($this->ann)->delete("{$this->base}/{$theirs->id}")->assertNotFound();
    $this->actingAs($this->ann)->patch("{$this->base}/{$theirs->id}", ['active' => false])->assertNotFound();
    $this->actingAs($this->ann)->post("{$this->base}/{$theirs->id}/rotate")->assertNotFound();
    $this->actingAs($this->ann)->post("{$this->base}/{$theirs->id}/test")->assertNotFound();
    $this->actingAs($this->ann)->get("{$this->base}/{$theirs->id}/deliveries")->assertNotFound();
    expect(Webhook::count())->toBe(2);

    $this->actingAs($this->ann)->delete("{$this->base}/{$hook->id}")->assertRedirect();
    expect(Webhook::pluck('id')->all())->toBe([$theirs->id])->and(WebhookDelivery::count())->toBe(0);
});

test('send test event stores the delivery and shows its result', function () {
    // One fake for the whole test (a later Http::fake can't replace an earlier stub); the test changes the reply.
    $reply = 204;
    Http::fake(['hooks.example.com/*' => function () use (&$reply) {
        return Http::response('', $reply);
    }]);
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);

    $response = $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/test")->assertRedirect();
    $result = ($this->props)($this->actingAs($this->ann)->get($response->headers->get('Location')))['flash']['webhookTest'];

    $delivery = WebhookDelivery::sole();
    expect($result)->toMatchArray(['webhook' => $hook->id, 'status' => 'delivered', 'code' => 204, 'error' => null])
        ->and($delivery->event)->toBe('ping')->and($delivery->attempts)->toBe(1);
    Http::assertSentCount(1);

    $reply = 500;
    $response = $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/test");
    expect(($this->props)($this->actingAs($this->ann)->get($response->headers->get('Location')))['flash']['webhookTest'])->toMatchArray(['status' => 'failed', 'code' => 500, 'error' => 'HTTP 500']);
});

test('the delivery log shows payloads, newest first, 25 to a page', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    foreach (range(1, 27) as $i) {
        $hook->deliveries()->create(['event' => 'issue.created', 'payload' => ['n' => $i], 'status' => 'delivered', 'response_code' => 200, 'duration_ms' => 12, 'created_at' => now()->subMinutes(30 - $i)]);
    }

    $props = ($this->props)($this->actingAs($this->ann)->get("{$this->base}/{$hook->id}/deliveries")->assertOk());
    $rows = $props['deliveries']['data'];

    expect($rows)->toHaveCount(25)->and($rows[0]['payload'])->toBe(['n' => 27])
        ->and($rows[0])->toMatchArray(['event' => 'issue.created', 'status' => 'delivered', 'code' => 200, 'duration_ms' => 12, 'attempts' => 0])
        ->and($props['deliveries']['meta']['total'])->toBe(27)
        ->and($props['webhook']['id'])->toBe($hook->id)
        ->and(json_encode($props))->not->toContain('whsec_');

    $page2 = ($this->props)($this->actingAs($this->ann)->get("{$this->base}/{$hook->id}/deliveries?page=2"));
    expect($page2['deliveries']['data'])->toHaveCount(2);
});

test('Resend queues a new row for a delivery of this webhook only', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    $delivery = $hook->deliveries()->create(['event' => 'issue.created', 'payload' => ['n' => 1], 'status' => 'failed']);
    $otherHook = makeWebhook($this->project, $this->ann)['webhook'];
    $foreign = $otherHook->deliveries()->create(['event' => 'issue.created', 'payload' => ['n' => 2]]);

    $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/deliveries/{$foreign->id}/resend")->assertNotFound();
    $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/deliveries/nope/resend")->assertNotFound();
    expect(WebhookDelivery::count())->toBe(2);

    $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/deliveries/{$delivery->id}/resend")->assertRedirect();
    expect($hook->deliveries()->count())->toBe(2)->and($hook->deliveries()->where('status', 'pending')->sole()->payload)->toBe(['n' => 1]);

    // Off: Resend says to turn it on.
    $hook->update(['active' => false]);
    $this->actingAs($this->ann)->from($this->base)->post("{$this->base}/{$hook->id}/deliveries/{$delivery->id}/resend")->assertSessionHasErrors('webhook');
    expect($hook->deliveries()->count())->toBe(2);
});

test('test and Resend are throttled to 10 a minute per person', function () {
    Http::fake(['hooks.example.com/*' => Http::response('', 200)]);
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    $delivery = $hook->deliveries()->create(['event' => 'issue.created', 'payload' => ['n' => 1], 'status' => 'failed']);

    foreach (range(1, 5) as $i) {
        $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/test")->assertRedirect();
        $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/deliveries/{$delivery->id}/resend")->assertRedirect();
    }

    $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/test")->assertStatus(429);
    $this->actingAs($this->ann)->post("{$this->base}/{$hook->id}/deliveries/{$delivery->id}/resend")->assertStatus(429);
});

test('on Free the page says paused by plan, and create, edit, test and Resend open the plan-limit dialog data', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    $delivery = $hook->deliveries()->create(['event' => 'issue.created', 'payload' => ['n' => 1]]);
    app(Entitlements::class)->set($this->project->workspace, Entitlement::Webhooks, false, 'plan');

    $props = ($this->props)($this->actingAs($this->ann)->get($this->base)->assertOk());
    expect($props['paused'])->toBeTrue();
    $this->actingAs($this->ann)->get("{$this->base}/{$hook->id}/deliveries")->assertOk();

    foreach ([
        ['post', $this->base, ['url' => 'https://hooks.example.com/x', 'events' => ['issue.created']]],
        ['patch', "{$this->base}/{$hook->id}", ['active' => true]],
        ['post', "{$this->base}/{$hook->id}/test", []],
        ['post', "{$this->base}/{$hook->id}/deliveries/{$delivery->id}/resend", []],
    ] as [$method, $uri, $data]) {
        $this->actingAs($this->ann)->from($this->base)->{$method}($uri, $data)->assertRedirect($this->base)
            ->assertSessionHas('planLimit', fn ($p) => $p['limit'] === 'webhooks' && $p['message'] === "Your plan doesn't include webhooks. Upgrade to use them." && $p['allowed'] === 0);
        $this->flushSession();
    }
    expect(Webhook::count())->toBe(1)->and(WebhookDelivery::count())->toBe(1);
    Http::assertNothingSent();

    // Deleting still works: nothing is kept hostage.
    $this->actingAs($this->ann)->delete("{$this->base}/{$hook->id}")->assertRedirect();
    expect(Webhook::count())->toBe(0);
});

test('the webhook_disabled inbox item links to the project\'s webhooks page', function () {
    ['webhook' => $hook] = makeWebhook($this->project, $this->ann);
    app(NotificationService::class)->webhookDisabled($hook->forceFill(['disabled_reason' => 'failures'])->load('project'));
    $item = InboxItem::where('event', 'webhook_disabled')->where('user_id', $this->ann->id)->sole();

    $items = ($this->props)($this->actingAs($this->ann)->get(w('/notifications')))['items']['data'];
    expect($items[0]['link'])->toBe($this->base)->and($items[0]['issue'])->toBeNull();

    $this->actingAs($this->ann)->post(w("/notifications/{$item->id}/read"), ['open' => true])->assertRedirect($this->base);
    expect($item->fresh()->read_at)->not->toBeNull();

    // No longer an Admin: the click lands on the inbox, not a refusal.
    $this->project->members()->updateExistingPivot($this->ann->id, ['role' => 'member', 'direct_role' => 'member']);
    $this->actingAs($this->ann)->post(w("/notifications/{$item->id}/read"), ['open' => true])->assertRedirect(w('/notifications'));
});

/** Step 7 PR 3 scan, F1: the page that shows a new secret keeps it out of plain-text browser history. */
test('the webhooks page encrypts its browser history after create and rotate', function () {
    $this->actingAs($this->ann)->post($this->base, ['url' => 'https://hooks.example.com/x', 'events' => ['issue.created']]);
    $page = $this->get($this->base)->viewData('page');
    expect($page['encryptHistory'])->toBeTrue()
        ->and($page['props']['flash']['secret']['value'] ?? '')->toStartWith('whsec_');

    $this->post("{$this->base}/".Webhook::sole()->id.'/rotate');
    expect($this->get($this->base)->viewData('page')['encryptHistory'])->toBeTrue();
});
