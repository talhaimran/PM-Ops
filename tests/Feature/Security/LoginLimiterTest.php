<?php

use App\Models\User;

// GHSA-j2hx-42rj-gx4f in our own login: MySQL ignores some characters when it compares emails (U+034F here), so other
// spellings reach the same account. The limiter must count them together.

beforeEach(function () {
    $this->user = User::factory()->create(['email' => 'victim@example.com']);
    $this->try = fn (string $email, string $password = 'wrong') => $this->postJson('/login', ['email' => $email, 'password' => $password]);
});

test('other spellings of one account share its five tries', function () {
    foreach (range(1, 5) as $n) {
        ($this->try)('victim'.str_repeat("\u{034F}", $n).'@example.com')->assertJsonPath('errors.email.0', trans('auth.failed'));
    }

    ($this->try)('victim@example.com', 'password')->assertUnprocessable();
    ($this->try)("vic\u{034F}tim@example.com", 'password')->assertUnprocessable();
    $this->assertGuest();
});

test('one account being locked leaves another account and an unknown email alone', function () {
    $other = User::factory()->create();
    foreach (range(1, 5) as $n) {
        ($this->try)('victim@example.com');
    }

    ($this->try)('nobody@example.com')->assertJsonPath('errors.email.0', trans('auth.failed'));
    ($this->try)($other->email, 'password');
    $this->assertAuthenticatedAs($other);
});

test('an unknown email is limited too, with the same answer as a real one', function () {
    foreach (['nobody@example.com', 'victim@example.com'] as $email) {
        foreach (range(1, 5) as $n) {
            ($this->try)($email)->assertJsonPath('errors.email.0', trans('auth.failed'));
        }
        expect(($this->try)($email)->assertUnprocessable()->json('errors.email.0'))->toContain('Too many');
    }
});
