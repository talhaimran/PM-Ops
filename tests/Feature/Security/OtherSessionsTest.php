<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;

// PR 116 review: a password change or reset signs out every other session, so a stolen one can't outlive it.

beforeEach(function () {
    config(['session.driver' => 'database']);
    app('session')->setDefaultDriver('database');
    $this->user = User::factory()->create();
    $this->jars = [];

    /** One request from the browser called $device, which has its own cookies and session, as in production. */
    $this->from = function (string $device, string $method, string $url, array $data = [], array $server = []): TestResponse {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        app('auth')->forgetGuards();
        app('cookie')->flushQueuedCookies();
        $this->defaultCookies = $this->jars[$device] ?? [];
        $response = $this->call($method, $url, $data, $this->prepareCookiesForRequest(), [], $server);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->jars[$device][$cookie->getName()]);
            } else {
                $this->jars[$device][$cookie->getName()] = $response->getCookie($cookie->getName())->getValue();
            }
        }

        return $response;
    };
    $this->signIn = function (string $device, array $extra = []) {
        ($this->from)($device, 'POST', '/login', ['email' => $this->user->email, 'password' => 'password', ...$extra])->assertRedirect('/dashboard');
        ($this->from)($device, 'GET', '/profile')->assertOk();
    };
    $this->change = fn (string $device) => ($this->from)($device, 'PUT', '/password', [
        'current_password' => 'password', 'password' => 'new-long-password', 'password_confirmation' => 'new-long-password',
    ])->assertSessionHasNoErrors();
    $this->reset = fn () => ($this->from)('mail', 'POST', '/reset-password', [
        'token' => Password::createToken($this->user->fresh()), 'email' => $this->user->email, 'password' => 'new-long-password', 'password_confirmation' => 'new-long-password',
    ])->assertSessionHasNoErrors()->assertRedirect('/login');
});

test('changing the password keeps this session and signs out the others', function () {
    ($this->signIn)('mine');
    ($this->signIn)('thief');

    ($this->change)('mine');

    ($this->from)('thief', 'GET', '/profile')->assertRedirect('/login');
    ($this->from)('thief', 'GET', '/profile')->assertRedirect('/login');
    ($this->from)('mine', 'GET', '/profile')->assertOk();
});

test('a signed-out tab that saves goes to the login page', function () {
    ($this->signIn)('mine');
    ($this->signIn)('thief');
    ($this->change)('mine');

    // 303, not 302: a browser repeats a PUT or PATCH on a 302, and /login has none.
    ($this->from)('thief', 'PATCH', '/profile', ['name' => 'Thief'])->assertStatus(303)->assertRedirect('/login');
    expect($this->user->fresh()->name)->not->toBe('Thief');
});

test('a signed-out tab that asks for JSON gets a 401', function () {
    ($this->signIn)('mine');
    ($this->signIn)('thief');
    ($this->change)('mine');

    ($this->from)('thief', 'GET', '/profile', [], ['HTTP_ACCEPT' => 'application/json'])->assertUnauthorized();
});

test('resetting the password signs out every session', function () {
    ($this->signIn)('mine');
    ($this->signIn)('thief');

    ($this->reset)();

    ($this->from)('thief', 'GET', '/profile')->assertRedirect('/login');
    ($this->from)('mine', 'GET', '/profile')->assertRedirect('/login');
});

test('a stolen "remember me" cookie stops working too, and this browser keeps its own', function () {
    ($this->signIn)('mine', ['remember' => true]);
    ($this->signIn)('thief', ['remember' => true]);
    $expireSession = function (string $device) {
        unset($this->jars[$device][config('session.cookie')]);
    };
    $expireSession('thief');
    ($this->from)('thief', 'GET', '/profile')->assertOk();
    ($this->from)('thief', 'GET', '/profile')->assertOk();

    ($this->change)('mine');
    $expireSession('mine');
    $expireSession('thief');

    ($this->from)('thief', 'GET', '/profile')->assertRedirect('/login');
    ($this->from)('mine', 'GET', '/profile')->assertOk();
});

test('someone who had no password signs out every session by setting their first one', function () {
    $this->user->forceFill(['password' => null])->save();
    // As a Google sign-in leaves it: no password behind the session.
    $this->jars = [];
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
    $session = app('session.store');
    $session->put(Auth::guard('web')->getName(), $this->user->id);
    $session->save();
    $this->jars['thief'] = [config('session.cookie') => $session->getId()];
    ($this->from)('thief', 'GET', '/profile')->assertOk();

    ($this->reset)();

    ($this->from)('thief', 'GET', '/profile')->assertRedirect('/login');
});

test('a session with no record of its password is signed out, so one from before the deploy cannot adopt a new password', function (bool $changed) {
    ($this->signIn)('old');
    $store = app('session.store');
    $store->setId($this->jars['old'][config('session.cookie')]);
    $store->start();
    $store->forget('password_hash_web');
    $store->save();
    if ($changed) {
        ($this->signIn)('mine');
        ($this->change)('mine');
    }

    ($this->from)('old', 'GET', '/profile')->assertRedirect('/login');
    ($this->from)('old', 'GET', '/profile')->assertRedirect('/login');
})->with(['password changed before its next visit' => true, 'password not changed' => false]);

test('a sign-in with no password that loads no page before the first password is set does not survive it', function () {
    $this->user->forceFill(['password' => null])->save();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
    Auth::guard('web')->login($this->user->fresh());
    $session = app('session.store');
    $session->save();
    $this->jars['thief'] = [config('session.cookie') => $session->getId()];

    ($this->reset)();

    ($this->from)('thief', 'GET', '/profile')->assertRedirect('/login');
});
