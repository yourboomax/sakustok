<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireAdminTwoFactor;
use App\Services\TwoFactorGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

class PasswordController extends Controller
{
    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $user = app(TwoFactorGate::class)->changePassword($request, $validated['password']);
        if ($user->role === 'admin') {
            Auth::guard('web')->setUser($user);
            $request->session()->regenerate(true);
            $request->session()->put(RequireAdminTwoFactor::SESSION_KEY, RequireAdminTwoFactor::proof($user));
        }

        return back()->with('status', 'password-updated');
    }
}
