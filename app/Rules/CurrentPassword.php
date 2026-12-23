<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The signed-in person's own password, five wrong tries a minute across every form that asks for it. Use it instead of
 * Laravel's `current_password`, which has no limit. Per person, not per IP or session, so a stolen session can't get more tries.
 */
class CurrentPassword implements ValidationRule
{
    /** For someone who signed up with Google or GitHub (spec 7.0f). */
    public const NONE = 'You have no password yet. To set one, sign out and use "Forgot password".';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $user = Auth::user();
        if (! $user->hasPassword()) {
            $fail(self::NONE);

            return;
        }
        $key = "password-check:{$user->id}";

        // Counted before the check, so requests sent at the same moment rarely share one try.
        if (RateLimiter::hit($key) > 5) {
            $fail('Too many wrong passwords. Try again in '.RateLimiter::availableIn($key).' seconds.');
        } elseif (! is_string($value) || ! Hash::check($value, $user->getAuthPassword())) {
            $fail('validation.current_password')->translate();
        } else {
            RateLimiter::clear($key);
        }
    }
}
