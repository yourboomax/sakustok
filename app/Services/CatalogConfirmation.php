<?php

namespace App\Services;

use App\Http\Middleware\RequireAdminTwoFactor;
use Illuminate\Http\Request;

final class CatalogConfirmation
{
    private const KEY = 'admin.catalog_confirmation';

    private const SECONDS = 900;

    /** Hanya untuk sesi admin yang sudah lolos 2FA, bukan untuk akses keuangan atau akun. */
    private static function identity(Request $request): ?string
    {
        $admin = $request->user();
        if (! $request->hasSession() || ! $admin?->isAdmin() || ! $admin->hasTwoFactor()) {
            return null;
        }
        $session = $request->session();
        $proof = RequireAdminTwoFactor::proof($admin);
        if ($session->get(RequireAdminTwoFactor::SESSION_KEY) !== $proof) {
            return null;
        }

        return IntegrityKey::mac('admin.catalog', [$session->getId(), $proof]);
    }

    public static function valid(Request $request): bool
    {
        $identity = self::identity($request);
        if ($identity === null) {
            return false;
        }
        $grant = $request->session()->get(self::KEY);
        $now = now()->timestamp;

        return ($grant['identity'] ?? null) === $identity && is_int($grant['at'] ?? null)
            && $grant['at'] <= $now && $grant['at'] > $now - self::SECONDS;
    }

    public static function remember(Request $request): void
    {
        if ($identity = self::identity($request)) {
            $request->session()->put(self::KEY, ['identity' => $identity, 'at' => now()->timestamp]);
        }
    }
}
