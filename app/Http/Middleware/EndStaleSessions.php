<?php

namespace App\Http\Middleware;

use App\Services\SupportSessionService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Session\Middleware\AuthenticateSession;

/**
 * Signs a session out once the password it began with has changed (Laravel's check: the session keeps a hash of it). Two
 * differences: a signed-in session with no hash is signed out, where Laravel would give it the current password's, and a
 * support session (3-R19) is left alone, since it isn't the target's sign-in and has its own end.
 */
class EndStaleSessions extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        if (! $request->hasSession() || $request->session()->has(SupportSessionService::SESSION_KEY)) {
            return $next($request);
        }
        if ($request->user()?->getAuthPassword() && $request->session()->has($this->guard()->getName())
            && ! $request->session()->has('password_hash_web') && ! $this->guard()->viaRemember()) {
            // Signed in before this check existed, or before the account had a password (spec 7.0f): it may predate a
            // change. A "remember me" visit has no hash yet either, but its cookie carries one, checked by the parent.
            $this->logout($request);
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
