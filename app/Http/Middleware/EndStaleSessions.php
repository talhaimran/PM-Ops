<?php

namespace App\Http\Middleware;

use App\Services\SupportSessionService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Session\Middleware\AuthenticateSession;

/**
 * Signs a session out once the password it began with has changed (Laravel's check: the session keeps a hash of it). Two
 * differences: an account with no password (spec 7.0f) is remembered as such, so setting its first one ends its sessions
 * too, and a support session (3-R19) is left alone, since it isn't the target's sign-in and has its own end.
 */
class EndStaleSessions extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        if (! $request->hasSession() || $request->session()->has(SupportSessionService::SESSION_KEY)) {
            return $next($request);
        }
        if ($request->user() && ! $request->user()->getAuthPassword()) {
            $request->session()->put('password_hash_'.$this->auth->getDefaultDriver(), '');
        }

        return parent::handle($request, $next);
    }

    /** This runs outside Inertia's middleware, which would make it a 303: on a 302 a browser repeats a PUT or PATCH at /login. */
    protected function logout($request)
    {
        try {
            parent::logout($request);
        } catch (AuthenticationException $e) {
            throw $request->expectsJson() ? $e : new HttpResponseException(redirect()->guest(route('login'), 303));
        }
    }

    /** Always the web sign-in: an API request earlier in the same process (tests, a long-running server) changes the default. */
    protected function guard()
    {
        return $this->auth->guard('web');
    }
}
