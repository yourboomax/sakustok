<?php

namespace App\Http\Middleware;

use App\Services\AdminPasswordLogin;
use App\Services\AdminTwoFactorPolicy;
use App\Services\IntegrityKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Terapkan kebijakan pendaftaran hanya untuk admin tanpa autentikator.
 * Sesi admin yang sudah memakai 2FA selalu memerlukan bukti verifikasi.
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
            if (AdminTwoFactorPolicy::postponed()) {
                $request->session()->forget(['2fa.setup', '2fa.setup_admin']);
                if ($request->routeIs('two-factor.show')) {
                    return redirect()->route('admin.index');
                }
                abort_if($request->routeIs('two-factor.confirm', 'two-factor.destroy'), 403);

                return $next($request);
            }
            if (! self::required() || $request->routeIs('two-factor.show', 'two-factor.confirm')) {
                return $next($request);
            }

            if (AdminPasswordLogin::allowed($user)) {
                if ($request->session()->get(AdminPasswordLogin::SESSION_KEY) === AdminPasswordLogin::sessionProof($user)) {
                    return $next($request);
                }
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return $this->deny($request, 'login', 'Masuk kembali melalui halaman masuk admin dengan email dan kata sandi.');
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

    public static function required(): bool
    {
        return AdminTwoFactorPolicy::required();
    }

    /** Perubahan sandi atau aktivasi ulang 2FA juga membatalkan bukti sesi yang ditulis ulang permintaan paralel. */
    public static function proof(object $user): string
    {
        return IntegrityKey::mac('admin.session', [$user->id, $user->two_factor_secret, $user->getAuthPassword()]);
    }

    private function deny(Request $request, string $route, string $message): Response
    {
        return $request->expectsJson() ? response()->json(['message' => $message], 403)
            : redirect()->route($route)->withErrors([$route === 'login' ? 'email' : 'h2h' => $message]);
    }
}
