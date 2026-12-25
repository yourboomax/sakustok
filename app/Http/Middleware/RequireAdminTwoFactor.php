<?php

namespace App\Http\Middleware;

use App\Services\IntegrityKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seluruh route admin.* memerlukan 2FA aktif dan sesi yang benar-benar melewati kode 2FA.
 * Admin tanpa 2FA hanya dapat membuka halaman pengaturan 2FA. Sesi yang masuk lewat cookie
 * "ingat saya" tidak pernah melewati kode, jadi harus masuk ulang.
 */
class RequireAdminTwoFactor
{
    public const SESSION_KEY = '2fa.passed';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user?->role !== 'admin' || $request->routeIs('logout')) {
            return $next($request);
        }
        if (! $user->hasTwoFactor()) {
            if ($request->routeIs('two-factor.show', 'two-factor.confirm')) {
                return $next($request);
            }

            return $this->deny($request, 'two-factor.show', 'Akun admin wajib mengaktifkan verifikasi dua langkah sebelum memakai panel admin.');
        }
        if ($request->session()->get(self::SESSION_KEY) !== self::proof($user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->deny($request, 'login', 'Sesi belum melewati verifikasi dua langkah. Masuk kembali.');
        }

        return $next($request);
    }

    /** Perubahan sandi atau aktivasi ulang 2FA juga membatalkan bukti sesi yang ditulis ulang permintaan paralel. */
    public static function proof(object $user): string
    {
        return IntegrityKey::mac('admin.session', [$user->id, $user->two_factor_secret, $user->getAuthPassword()]);
    }

    private function deny(Request $request, string $route, string $message): Response
    {
        return $request->expectsJson() ? response()->json(['message' => $message], 403)
            : redirect()->route($route)->withErrors(['h2h' => $message, 'email' => $message]);
    }
}
