<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SocialSignInService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `confirm-access`: on every web route that creates access which outlives the session (a token, a person, a webhook, an AI
 * endpoint), so a hijacked session can't leave a way back in. Needs a sign-in or a password confirmation in this session
 * within auth.password_timeout. Refuses like PlanLimitReached: back, as a form error so the form keeps what was typed, with
 * what ConfirmAccessDialog shows.
 */
class ConfirmAccess
{
    public function __construct(private SocialSignInService $social) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (now()->unix() - $request->session()->get('auth.password_confirmed_at', 0) <= config('auth.password_timeout')) {
            return $next($request);
        }
        $message = 'Confirm it’s you, then try again.';

        return $request->expectsJson()
            ? response()->json(['message' => $message], 423)
            : back()->withErrors(['confirm_access' => $message])->with('confirmAccess', $this->ways($request->user()));
    }

    /** @return array{hasPassword: bool, providers: list<string>} someone with no password (spec 7.0f) uses a linked provider */
    private function ways(User $user): array
    {
        return [
            'hasPassword' => $user->hasPassword(),
            'providers' => $user->hasPassword() ? [] : array_values(array_intersect($this->social->configured(), $user->socialAccounts()->pluck('provider')->all())),
        ];
    }
}
