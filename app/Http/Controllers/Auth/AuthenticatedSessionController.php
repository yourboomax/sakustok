<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\AdminPasswordLogin;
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
        return view('auth.login', ['private' => request()->routeIs('private.create')]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->session()->forget(['2fa.pending', '2fa.expires', '2fa.role', AdminPasswordLogin::SESSION_KEY]);
        $request->authenticate();

        $request->session()->regenerate();

        if ($request->routeIs('private.store')) {
            $request->session()->forget('url.intended');
        }

        // Akun ber-2FA harus melewati tantangan kode sebelum sesi dianggap terautentikasi penuh.
        if ($request->user()->hasTwoFactor()) {
            $request->session()->put(['2fa.role' => $request->user()->role, '2fa.pending' => $request->user()->id, '2fa.expires' => now()->addMinutes(10)]);
            Auth::guard('web')->logout();

            return redirect()->route('two-factor.challenge');
        }

        if ($request->routeIs('private.store') && AdminPasswordLogin::allowed($request->user())) {
            $request->session()->put(AdminPasswordLogin::SESSION_KEY, AdminPasswordLogin::sessionProof($request->user()));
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
