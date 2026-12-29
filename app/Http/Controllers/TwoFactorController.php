<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use App\Services\AdminPasswordLogin;
use App\Services\CredentialService;
use App\Services\H2hException;
use App\Services\TwoFactorFailed;
use App\Services\TwoFactorGate;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorController extends Controller
{
    public function show(Request $request, TwoFactorService $twoFactor): View
    {
        $user = $request->user();
        // Secret sementara hanya ada di sesi sampai kode pertama dikonfirmasi.
        if ($user->role === 'admin' && $request->session()->get('2fa.setup_admin') !== $user->id) {
            $request->session()->forget('2fa.setup');
        }
        $pending = $request->session()->get('2fa.setup');
        if (! $user->hasTwoFactor() && $pending === null) {
            $pending = $twoFactor->generateSecret();
            $request->session()->put('2fa.setup', $pending);
            if ($user->role === 'admin') {
                $request->session()->put('2fa.setup_admin', $user->id);
            }
        }

        return view('profile.two-factor', [
            'enabled' => $user->hasTwoFactor(),
            'secret' => $user->hasTwoFactor() ? null : $pending,
            'uri' => $user->hasTwoFactor() ? null : $twoFactor->uri($pending, $user->email),
        ]);
    }

    public function confirm(Request $request, TwoFactorService $twoFactor, TwoFactorGate $gate): Response
    {
        $user = $request->user();
        $request->validate([
            'code' => ['required', 'string', 'max:20'],
            // Sesi admin yang dibajak tidak boleh memasang autentikator milik penyerang.
            'password' => [$user->role === 'admin' ? 'required' : 'nullable', 'current_password'],
        ]);
        $secret = $request->session()->get('2fa.setup');
        if ($user->role === 'admin' && $request->session()->get('2fa.setup_admin') !== $user->id) {
            $secret = null;
        }
        $codes = $twoFactor->recoveryCodes();
        try {
            $user = $gate->transaction($user->id, 'setup', function () use ($user, $twoFactor, $secret, $request, $codes) {
                $locked = User::lockForUpdate()->findOrFail($user->id);
                if ($locked->role === 'admin' && ! Hash::check((string) $request->input('password'), $locked->password)) {
                    throw ValidationException::withMessages(['password' => 'Kata sandi tidak cocok.']);
                }
                $step = is_string($secret) ? $twoFactor->step($secret, (string) $request->input('code')) : null;
                if ($locked->hasTwoFactor() || $locked->isFrozen() || $step === null) {
                    throw new TwoFactorFailed('13', 'Kode tidak cocok. Pastikan aplikasi autentikator memakai kunci yang ditampilkan.', 422);
                }
                // Kode aktivasi langsung dianggap terpakai.
                $locked->forceFill([
                    'two_factor_secret' => $secret, 'two_factor_last_step' => $step,
                    'two_factor_recovery_codes' => array_map(fn (string $code) => hash('sha256', $code), $codes),
                    'two_factor_confirmed_at' => now(),
                ])->save();
                if ($locked->role === 'admin') {
                    AdminPasswordLogin::end($locked);
                    $locked->revokeAdminSessions();
                }
                $this->log($request, $locked, 'enabled');

                return $locked;
            });
        } catch (H2hException $error) {
            throw ValidationException::withMessages(['code' => $error->getMessage()]);
        }
        $request->session()->forget(['2fa.setup', '2fa.setup_admin', AdminPasswordLogin::SESSION_KEY]);
        $request->session()->regenerate();
        $request->session()->put(RequireAdminTwoFactor::SESSION_KEY, RequireAdminTwoFactor::proof($user));
        auth()->setUser($user);

        return response()->view('profile.two-factor', ['enabled' => true, 'codes' => $codes,
            'secret' => null, 'uri' => null])->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, TwoFactorGate $gate): RedirectResponse
    {
        $user = $request->user();
        $admin = $user->role === 'admin';
        // Wajib sandi ulang agar sesi yang dibajak tidak bisa mematikan 2FA diam-diam. Admin juga
        // wajib membuktikan autentikator yang masih aktif.
        $request->validate([
            'password' => ['required', 'current_password'],
            'code' => [$admin ? 'required' : 'nullable', 'string', 'max:20'],
        ]);
        try {
            $gate->transaction($user->id, 'disable', function () use ($user, $gate, $request) {
                $code = preg_replace('/\s+/', '', (string) $request->input('code'));
                $locked = User::lockForUpdate()->findOrFail($user->id);
                if ($locked->role === 'admin') {
                    if (! Hash::check((string) $request->input('password'), $locked->password)) {
                        throw ValidationException::withMessages(['password' => 'Kata sandi tidak cocok.']);
                    }
                    $gate->consume($locked->id, $code);
                }
                $locked->forceFill([
                    'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
                ])->save();
                if ($locked->role === 'admin') {
                    $locked->revokeAdminSessions();
                    app(CredentialService::class)->revokeForAdminReset($locked, $locked);
                }
                $this->log($request, $locked, 'disabled');
            });
        } catch (H2hException $error) {
            throw ValidationException::withMessages(['code' => $error->getMessage()]);
        }
        $request->session()->forget(RequireAdminTwoFactor::SESSION_KEY);

        return back()->with('notice', $admin && RequireAdminTwoFactor::required()
            ? 'Verifikasi dua langkah dinonaktifkan. Panel admin terkunci sampai Anda memasang autentikator baru.'
            : 'Verifikasi dua langkah dinonaktifkan.');
    }

    private function log(Request $request, User $user, string $change): void
    {
        DB::table('security_events')->insert(['event' => 'auth.two_factor_'.$change, 'user_id' => $user->id,
            'ip' => $request->ip(), 'http_status' => 200, 'created_at' => now()]);
        DB::table('audit_logs')->insert(['actor_id' => $user->id, 'action' => 'account.two_factor_'.$change, 'subject_type' => 'user',
            'subject_id' => $user->id, 'after' => json_encode(['role' => $user->role], JSON_THROW_ON_ERROR), 'ip' => $request->ip(), 'created_at' => now()]);
    }
}
