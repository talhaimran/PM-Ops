<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

// PR 115 review: every place that asks a signed-in person for their password shares one limit, so a hijacked session
// can't be used to guess it.

dataset('password checks', [
    'confirm password' => ['post', '/confirm-password', 'password'],
    'change password' => ['put', '/password', 'current_password'],
    'turn on two-factor' => ['post', '/profile/two-factor', 'password'],
    'new recovery codes' => ['post', '/profile/two-factor/recovery-codes', 'password'],
    'turn off two-factor' => ['delete', '/profile/two-factor', 'password'],
    'delete account' => ['delete', '/profile', 'password'],
]);

beforeEach(function () {
    $this->freezeTime();
    $this->user = User::factory()->create();
    $this->check = fn (string $method, string $url, string $field, mixed $password, ?User $as = null) => $this->actingAs($as ?? $this->user)
        ->json($method, $url, [$field => $password, ...($url === '/password' ? ['password' => 'new-long-password', 'password_confirmation' => 'new-long-password'] : [])]);
    $this->wrong = fn (int $times, ?User $as = null) => collect(range(1, $times))->each(
        fn () => ($this->check)('post', '/confirm-password', 'password', 'wrong', $as)->assertJsonPath('errors.password.0', trans('validation.current_password')));
});

test('after five wrong tries even the right password is refused for a minute', function (string $method, string $url, string $field) {
    foreach (range(1, 5) as $n) {
        ($this->check)($method, $url, $field, 'wrong')->assertUnprocessable()->assertJsonPath("errors.{$field}.0", trans('validation.current_password'));
    }

    ($this->check)($method, $url, $field, 'password')->assertUnprocessable()->assertJsonPath("errors.{$field}.0", 'Too many wrong passwords. Try again in 60 seconds.');
    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue()
        ->and($this->user->fresh()->two_factor_secret)->toBeNull();

    $this->travel(61)->seconds();
    // New recovery codes still answers that two-factor is off; the limit itself is gone.
    expect(($this->check)($method, $url, $field, 'password')->getContent())->not->toContain('Too many wrong passwords');
})->with('password checks');

test('tries at one place count at every other', function (string $method, string $url, string $field) {
    ($this->wrong)(5);

    ($this->check)($method, $url, $field, 'password')->assertUnprocessable()->assertJsonPath("errors.{$field}.0", 'Too many wrong passwords. Try again in 60 seconds.');
})->with('password checks');

test('the right password starts the count again, and nobody else is limited', function () {
    ($this->wrong)(4);
    ($this->check)('post', '/confirm-password', 'password', 'password')->assertRedirect();
    ($this->wrong)(5);

    ($this->check)('post', '/confirm-password', 'password', 'password', User::factory()->create())->assertRedirect();
});

test('a password that is not text is refused, not an error', function (string $method, string $url, string $field) {
    ($this->check)($method, $url, $field, ['x'])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with('password checks');

test('someone with no password (social sign-in only) is refused', function () {
    $this->user->forceFill(['password' => null])->save();

    ($this->check)('post', '/confirm-password', 'password', 'anything')->assertUnprocessable();
});

/** Without this a stolen session could point the account at its own inbox and reset the password (PR 115 follow-up review, high). */
test('changing the email needs the current password', function () {
    $old = $this->user->email;
    $patch = fn (array $data) => $this->actingAs($this->user->fresh())->patchJson('/profile', $data);

    $patch(['email' => 'thief@example.com'])->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'Enter your current password to change your email.');
    $patch(['email' => 'thief@example.com', 'current_password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
    expect($this->user->fresh()->email)->toBe($old);

    $patch(['email' => 'mine@example.com', 'current_password' => 'password'])->assertRedirect();
    expect($this->user->fresh()->email)->toBe('mine@example.com');
});

test('email changes share the limit, and other profile changes need no password', function () {
    ($this->wrong)(5);
    $patch = fn (array $data) => $this->actingAs($this->user->fresh())->patchJson('/profile', $data);

    $patch(['email' => 'mine@example.com', 'current_password' => 'password'])->assertJsonPath('errors.current_password.0', 'Too many wrong passwords. Try again in 60 seconds.');
    $patch(['name' => 'New name', 'email' => $this->user->email, 'current_password' => ''])->assertRedirect();
    $patch(['my_issues_group' => 'priority'])->assertRedirect();
    expect($this->user->fresh()->name)->toBe('New name');
});

test('someone with no password is told how to set one before changing their email', function () {
    $this->user->forceFill(['password' => null])->save();

    foreach ([[], ['current_password' => 'anything']] as $extra) {
        $this->actingAs($this->user)->patchJson('/profile', ['email' => 'thief@example.com', ...$extra])->assertUnprocessable()
            ->assertJsonPath('errors.current_password.0', 'You have no password yet. To set one, sign out and use "Forgot password".');
    }
});
