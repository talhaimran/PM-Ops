<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\CurrentPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirm password view.
     */
    public function show(): Response
    {
        return Inertia::render('Auth/ConfirmPassword');
    }

    /**
     * Confirm the user's password.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', new CurrentPassword]]);
        $request->session()->passwordConfirmed();

        // ConfirmAccessDialog confirms on top of the page the person is working in.
        return $request->boolean('stay') ? back() : redirect()->intended('/dashboard');
    }
}
