<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        // Akun ber-2FA harus melewati tantangan kode sebelum sesi dianggap terautentikasi penuh.
        if ($request->user()->hasTwoFactor()) {
            $request->session()->put(['2fa.pending' => $request->user()->id, '2fa.expires' => now()->addMinutes(10)]);
            Auth::guard('web')->logout();

            return redirect()->route('two-factor.challenge');
        }

        return redirect()->intended(route($request->user()->isAdmin() ? 'admin.index' : 'dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
