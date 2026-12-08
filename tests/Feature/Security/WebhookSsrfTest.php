<?php

use App\Jobs\DeliverWebhook;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AiEndpoint;
use App\Services\AiRequestGuard;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// Spec 7.14, 7-R2 (Review Focus 1): a webhook URL never reaches inside: refused at save where static, and at every send
// (DNS rebinding) with no request made; a redirect is a failure and isn't followed.

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('internal and non-https URLs are refused at save', function (string $url) {
    expect(fn () => makeWebhook($this->project, $this->ann, ['url' => $url]))->toThrow(ValidationException::class);
})->with([
    'https://169.254.169.254/', 'https://[::ffff:10.0.0.1]/', 'https://2130706433/', 'http://example.com/hook',
    'http://localhost/hook', 'https://localhost/hook', 'https://127.0.0.1/', 'https://[::1]/', 'https://user:pw@hooks.example.com/',
    'https://hooks.example.com/#frag', 'https://metadata.google.internal/', 'ftp://hooks.example.com/',
]);

test('the messages say webhook URL, and a query string is allowed', function () {
    expect(AiEndpoint::problem('http://example.com', 'webhook'))->toContain('https://')
        ->and(AiEndpoint::problem('https://hooks.example.com/in?token=abc', 'webhook'))->toBeNull()
        ->and(AiEndpoint::problem('https://hooks.example.com/in?token=abc'))->not->toBeNull()
        ->and(AiEndpoint::problem('https://api.github.com', 'github'))->toBeNull()
        ->and(AiEndpoint::problem('http://localhost', 'github'))->not->toBeNull();
});

test('http://localhost is allowed for webhooks only in local development', function () {
    expect(AiEndpoint::problem('http://localhost:8080/hook', 'webhook'))->not->toBeNull();

    app()->detectEnvironment(fn () => 'local');
    try {
        expect(AiEndpoint::problem('http://localhost:8080/hook', 'webhook'))->toBeNull()
            ->and(AiEndpoint::problem('http://hooks.example.com/hook', 'webhook'))->not->toBeNull();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

test('the GitHub guard works for a public https host', function () {
    expect(AiRequestGuard::options('https://api.github.com/repos/a/b', 'github')['curl'][CURLOPT_RESOLVE])->toBe(['api.github.com:443:93.184.216.34']);
});

test('a host public at save that resolves to a private address at send is refused with no request made', function () {
    makeWebhook($this->project, $this->ann, ['url' => 'https://internal.example/hook', 'events' => ['issue.created']]);
    makeIssue($this->project, $this->ann);
    AiRequestGuard::resolveUsing(fn () => ['10.0.0.5']);

    expect(fn () => app()->call([new DeliverWebhook(WebhookDelivery::sole()->id), 'handle']))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
    expect(WebhookDelivery::sole()->error)->toStartWith('Refused: ')->toContain('private')
        ->and(WebhookDelivery::sole()->response_code)->toBeNull();
});

test('a test event to a host now resolving inside is refused too', function () {
    $hook = makeWebhook($this->project, $this->ann)['webhook'];
    AiRequestGuard::resolveUsing(fn () => ['169.254.169.254']);

    $delivery = app(WebhookService::class)->sendTest($hook, $this->ann);

    Http::assertNothingSent();
    expect($delivery->status)->toBe('failed')->and($delivery->error)->toStartWith('Refused: ');
});

test('a 302 to 127.0.0.1 is a failure and is not followed', function () {
    makeWebhook($this->project, $this->ann, ['events' => ['issue.created']]);
    makeIssue($this->project, $this->ann);
    Http::fake(['hooks.example.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/']), '127.0.0.1/*' => Http::response('', 200)]);

    expect(fn () => app()->call([new DeliverWebhook(WebhookDelivery::sole()->id), 'handle']))->toThrow(RuntimeException::class);

    Http::assertSentCount(1);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '127.0.0.1'));
    expect(WebhookDelivery::sole())->status->toBe('pending')->response_code->toBe(302);
});

test('the send pins the checked IP, turns redirects and the proxy off', function () {
    $options = AiRequestGuard::options('https://hooks.example.com/pm?x=1', 'webhook');

    expect($options)->toMatchArray(['allow_redirects' => false, 'proxy' => ''])
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:93.184.216.34']);
});
