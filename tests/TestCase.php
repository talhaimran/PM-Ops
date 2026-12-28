<?php

namespace Tests;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // MCP OAuth signs tokens with Passport's keys (gitignored): a fresh clone or CI has none until this runs once.
        if (! file_exists(storage_path('oauth-private.key'))) {
            Artisan::call('passport:keys', ['--force' => true]);
        }
    }

    /** Like a real sign-in, it counts as a recent password (ConfirmAccess); set auth.password_confirmed_at to 0 for an old session. */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);

        return $guard === null ? $this->withSession(['auth.password_confirmed_at' => now()->unix()]) : $this;
    }
}
