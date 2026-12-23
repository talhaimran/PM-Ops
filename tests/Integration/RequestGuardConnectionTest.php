<?php

use App\Services\AiRequestGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// AiRequestGuardTest fakes HTTP, so it can't see Guzzle or curl drop an option. Here the guard's own options go through the
// real handler to a real server: a redirect isn't followed, the pin decides the address, and an environment proxy is ignored.

const PROXY_ENV = ['http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];

beforeEach(function () {
    // The machine's own proxy settings would decide the controls; afterEach puts them back.
    $this->env = array_combine(PROXY_ENV, array_map(getenv(...), PROXY_ENV));
    $this->globals = [$_SERVER, $_ENV];
    foreach (PROXY_ENV as $name) {
        putenv($name);
        unset($_SERVER[$name], $_ENV[$name]);
    }
    config(['pm.edition' => 'self_hosted']);
    $this->port = random_int(20000, 40000);
    $this->landed = tempnam(sys_get_temp_dir(), 'landed');
    unlink($this->landed);
    $this->server = Process::env(['LANDED_FILE' => $this->landed])->start([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", base_path('tests/Integration/fixtures/redirect-router.php')]);
    retry(50, fn () => fsockopen('127.0.0.1', $this->port) ?: throw new RuntimeException('not up'), 100);
});

afterEach(function () {
    [$_SERVER, $_ENV] = $this->globals;
    foreach ($this->env as $name => $value) {
        putenv($value === false ? $name : "{$name}={$value}");
    }
    $this->server->stop();
    @unlink($this->landed);
});

test('a real 302 is not followed', function () {
    $base = "http://127.0.0.1:{$this->port}";

    expect(AiRequestGuard::http($base)->get("{$base}/events")->status())->toBe(302)
        ->and(file_exists($this->landed))->toBeFalse();
    // The control: the same request without the guard does follow it.
    expect(Http::get("{$base}/events")->status())->toBe(200)
        ->and(file_exists($this->landed))->toBeTrue();
});

test('the connection goes to the pinned address, never to a fresh lookup of the host', function () {
    $options = AiRequestGuard::options("http://localhost:{$this->port}");
    expect($options['curl'][CURLOPT_RESOLVE])->toBe(["localhost:{$this->port}:127.0.0.1"]);

    // .invalid never resolves, so only the pin can get this request to the server.
    $options['curl'][CURLOPT_RESOLVE] = ["pinned.invalid:{$this->port}:127.0.0.1"];
    expect(Http::withOptions($options)->get("http://pinned.invalid:{$this->port}/events")->status())->toBe(302);
});

test('a proxy set in the environment is not used', function () {
    foreach (array_slice(PROXY_ENV, 0, 4) as $name) {
        putenv("{$name}=http://127.0.0.1:1");
    }
    $base = "http://127.0.0.1:{$this->port}";

    expect(AiRequestGuard::http($base)->get("{$base}/events")->status())->toBe(302)
        // The control: without the guard the dead proxy is used and the request fails.
        ->and(fn () => Http::get("{$base}/events"))->toThrow(Exception::class);
});
