<?php

use App\Jobs\DeliverWebhook;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\AiRequestGuard;
use App\Services\WebhookService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

// Spec 7.14 (7-R9, Review Focus 5): a webhook secret is shown once and then appears in no row, job payload, log line or
// exception message; neither does a token in the URL's query.

beforeEach(function () {
    config(['queue.default' => 'database']);
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->logged = [];
    Event::listen(MessageLogged::class, fn (MessageLogged $m) => $this->logged[] = $m->message.json_encode($m->context));
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

/** Every place a secret could leak to, as one string; the webhook's own row keeps its URL (query included), so $withWebhook = false leaves it out. */
function everywhere(bool $withWebhook = true): string
{
    return collect([
        $withWebhook ? DB::table('webhooks')->get() : [], $withWebhook ? Webhook::all()->toArray() : [],
        DB::table('webhook_deliveries')->get(), DB::table('audit_logs')->get(),
        DB::table('jobs')->get(), DB::table('failed_jobs')->get(), DB::table('notifications')->get(), WebhookDelivery::all()->toArray(),
    ])->map(fn ($rows) => json_encode($rows))->implode("\n").implode("\n", test()->logged);
}

test('after create, rotate, deliveries and failures the secrets and the URL token appear nowhere', function () {
    ['webhook' => $hook, 'secret' => $first] = makeWebhook($this->project, $this->ann, ['url' => 'https://hooks.example.com/pm?token=url-token-123']);
    $second = app(WebhookService::class)->rotateSecret($hook, $this->ann);
    makeIssue($this->project, $this->ann);
    $delivery = WebhookDelivery::sole();
    Http::fake(fn () => throw new ConnectionException("cURL error 7: could not reach https://hooks.example.com/pm?token=url-token-123 with {$second}"));

    $thrown = null;
    try {
        app()->call([new DeliverWebhook($delivery->id), 'handle']);
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }
    expect($thrown)->not->toBeNull()->not->toContain($second)->not->toContain('url-token-123');
    app(WebhookService::class)->sendTest($hook->fresh(), $this->ann);

    expect(DB::table('jobs')->count())->toBeGreaterThan(0)
        ->and($delivery->fresh()->error)->toBe('Could not connect');
    foreach ([$first, $second] as $secret) {
        expect(everywhere())->not->toContain($secret);
    }
    expect(everywhere(withWebhook: false))->not->toContain('url-token-123');
    expect(AuditLog::count())->toBeGreaterThan(1);
});
