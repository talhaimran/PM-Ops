<?php

use App\Models\User;
use App\Models\WorkspaceInvitation;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

// The egulias/email-validator advisories of 2026-12: line breaks that become SMTP commands, and a domain that takes quadratic time.

dataset('hostile emails', [
    'a line break after a domain literal' => ["a@[127.0.0.1]>\r\nRCPT TO:<x@evil.test>\r\nNOOP"],
    'a line break in a quoted local part' => ["\"a\r\nRCPT TO:<x@evil.test>\r\nb\"@example.com"],
    'a line break in a comment' => ["a(\r\nb)@example.com"],
    'a line break in a domain literal' => ["a@[127.0.0.1\r\nRCPT]"],
    'a 240 KB domain label' => [fn () => 'a@x'.str_repeat("\u{0301}", 60000).str_repeat("\u{0316}", 60000).'.com'],
]);

test('every form that takes an email refuses it at once and sends nothing', function (string $email) {
    Mail::fake();
    Notification::fake();
    $owner = User::factory()->create();
    makeProject($owner);
    [$users, $invitations] = [User::count(), WorkspaceInvitation::count()];
    $password = ['password' => 'Long-enough-pass-1', 'password_confirmation' => 'Long-enough-pass-1'];
    $start = microtime(true);

    $this->post('/register', ['name' => 'Eve', 'email' => $email, ...$password])->assertSessionHasErrors('email');
    $this->post('/login', ['email' => $email, 'password' => 'x'])->assertSessionHasErrors('email');
    $this->post('/forgot-password', ['email' => $email])->assertSessionHasErrors('email');
    $this->post('/reset-password', ['token' => 'x', 'email' => $email, ...$password])->assertSessionHasErrors('email');
    $this->actingAs($owner);
    $this->patch('/profile', ['email' => $email, 'current_password' => 'password'])->assertSessionHasErrors('email');
    $this->post(w('/settings/members/invitations'), ['email' => $email, 'role' => 'member'])->assertSessionHasErrors('email');
    $this->post(w('/projects/WEB/invitations'), ['email' => $email, 'role' => 'member'])->assertSessionHasErrors('email');
    apiAsPerson($owner);
    $this->postJson('/api/v1/projects/WEB/invitations', ['email' => $email, 'role' => 'member'])->assertJsonValidationErrors('email');

    // One slow check of the 240 KB label took over 5 seconds on 4.0.4.
    expect(microtime(true) - $start)->toBeLessThan(5.0)
        ->and(User::count())->toBe($users)->and(WorkspaceInvitation::count())->toBe($invitations);
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
})->with('hostile emails');

test('the email package itself refuses it at once, for code that skips the email rule', function (string $email) {
    $start = microtime(true);

    expect((new EmailValidator)->isValid($email, new RFCValidation))->toBeFalse()
        ->and(microtime(true) - $start)->toBeLessThan(1.0);
})->with('hostile emails');
