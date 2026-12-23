<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\CurrentPassword;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', new CurrentPassword],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        // Saves the new password and renews this browser's "remember me" cookie, which names the old one. EndStaleSessions
        // then signs the other sessions out.
        $request->user()->password = Hash::make($validated['password']);
        Auth::logoutOtherDevices($validated['password']);
        app(AuditLogger::class)->forEveryWorkspaceOf($request->user(), 'auth.password_changed');

        return back();
    }
}
