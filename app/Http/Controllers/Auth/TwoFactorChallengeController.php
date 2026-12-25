<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use App\Services\H2hException;
use App\Services\TwoFactorFailed;
use App\Services\TwoFactorGate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        return $this->pending($request) ? view('auth.two-factor-challenge') : redirect()->route('login');
    }

    public function store(Request $request, TwoFactorGate $gate): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $this->pending($request);
        if (! $user) {
            throw ValidationException::withMessages(['code' => 'Sesi verifikasi kedaluwarsa. Masuk kembali.']);
        }

        $code = preg_replace('/\s+/', '', (string) $request->input('code'));
        try {
            // Kode TOTP dan kode pemulihan dipakai di bawah kunci akun, tepat satu kali.
            $recovered = $gate->transaction($user->id, 'login', function () use ($gate, $user, $code) {
                if ($gate->consumeRecovery($user->id, $code)) {
                    return true;
                }
                $gate->consume($user->id, $code);

                return false;
            });
        } catch (TwoFactorFailed) {
            throw ValidationException::withMessages(['code' => 'Kode tidak cocok atau sudah dipakai. Tunggu kode baru di aplikasi autentikator lalu coba lagi.']);
        } catch (H2hException $error) {
            throw ValidationException::withMessages(['code' => $error->getMessage()]);
        }

        $request->session()->forget(['2fa.pending', '2fa.expires', '2fa.role']);
        $request->session()->regenerate();
        Auth::login($user);
        $request->session()->put(RequireAdminTwoFactor::SESSION_KEY, RequireAdminTwoFactor::proof($user));
        DB::table('security_events')->insert([
            'event' => $recovered ? 'auth.two_factor_recovery_used' : 'auth.two_factor_passed', 'user_id' => $user->id, 'ip' => $request->ip(),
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
