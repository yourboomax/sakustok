<?php

namespace App\Http\Controllers;

use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TwoFactorController extends Controller
{
    public function show(Request $request, TwoFactorService $twoFactor): View
    {
        $user = $request->user();
        // Secret sementara hanya ada di sesi sampai kode pertama dikonfirmasi.
        $pending = $request->session()->get('2fa.setup');
        if (! $user->hasTwoFactor() && $pending === null) {
            $pending = $twoFactor->generateSecret();
            $request->session()->put('2fa.setup', $pending);
        }

        return view('profile.two-factor', [
            'enabled' => $user->hasTwoFactor(),
            'secret' => $user->hasTwoFactor() ? null : $pending,
            'uri' => $user->hasTwoFactor() ? null : $twoFactor->uri($pending, $user->email),
        ]);
    }

    public function confirm(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();
        $secret = $request->session()->get('2fa.setup');
        if ($user->hasTwoFactor() || $secret === null || ! $twoFactor->verify($secret, (string) $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'Kode tidak cocok. Pastikan aplikasi autentikator memakai kunci yang ditampilkan.']);
        }
        $codes = $twoFactor->recoveryCodes();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => array_map(fn (string $code) => hash('sha256', $code), $codes),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $request->session()->forget('2fa.setup');
        $request->session()->flash('recovery_codes', $codes);

        return back()->with('notice', 'Verifikasi dua langkah aktif. Simpan kode pemulihan Anda sekarang; kode ini tidak ditampilkan lagi.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        // Wajib sandi ulang agar sesi yang dibajak tidak bisa mematikan 2FA diam-diam.
        $request->validate(['password' => ['required', 'current_password']]);
        $request->user()->forceFill([
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
        ])->save();

        return back()->with('notice', 'Verifikasi dua langkah dinonaktifkan.');
    }
}
