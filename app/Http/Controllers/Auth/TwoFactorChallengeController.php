<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        return $this->pending($request) ? view('auth.two-factor-challenge') : redirect()->route('login');
    }

    public function store(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $this->pending($request);
        if (! $user) {
            throw ValidationException::withMessages(['code' => 'Sesi verifikasi kedaluwarsa. Masuk kembali.']);
        }

        $code = preg_replace('/\s+/', '', (string) $request->input('code'));
        $recovery = collect($user->two_factor_recovery_codes ?? []);
        $index = $recovery->search(fn (string $hash) => hash_equals($hash, hash('sha256', strtoupper($code))));
        if ($index === false && ! $twoFactor->verify((string) $user->two_factor_secret, $code)) {
            throw ValidationException::withMessages(['code' => 'Kode tidak cocok. Periksa aplikasi autentikator lalu coba lagi.']);
        }
        if ($index !== false) {
            // Kode pemulihan hanya sekali pakai.
            $recovery->forget($index);
            $user->forceFill(['two_factor_recovery_codes' => $recovery->values()->all()])->save();
        }

        $request->session()->forget(['2fa.pending', '2fa.expires', '2fa.role']);
        $request->session()->regenerate();
        Auth::login($user);
        \Illuminate\Support\Facades\DB::table('security_events')->insert([
            'event' => 'auth.two_factor_passed', 'user_id' => $user->id, 'ip' => $request->ip(),
            'http_status' => 200, 'created_at' => now(),
        ]);

        if ($user->isAdmin()) {
            $request->session()->forget('url.intended');

            return redirect()->route('admin.index');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function pending(Request $request): ?User
    {
        $id = $request->session()->get('2fa.pending');
        $expires = $request->session()->get('2fa.expires');
        if (! $id || ! $expires || now()->greaterThan($expires)) {
            return null;
        }

        $user = User::find($id);
        if ($user?->role === 'admin' && $user->isFrozen()) {
            $request->session()->forget(['2fa.pending', '2fa.expires', '2fa.role']);

            return null;
        }

        return $user?->hasTwoFactor() && $user->role === $request->session()->get('2fa.role') ? $user : null;
    }
}
