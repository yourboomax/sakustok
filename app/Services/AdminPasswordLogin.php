<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Izin terbatas untuk penerima undangan tertentu yang belum memasang 2FA.
 * Izin undangan terikat pada bukti asli dan hanya dapat dipindahkan sekali saat aktivasi.
 */
final class AdminPasswordLogin
{
    private const PENDING = 'admin.password.invitation.';

    private const ACTIVE = 'admin.password.user.';

    public const SESSION_KEY = 'admin.password_login';

    /** Dipanggil di dalam transaksi setelah pengirim, penerima, dan tanda tangan diperiksa. */
    public static function allowInvitation(object $row): void
    {
        abort_unless(app()->runningInConsole() && DB::transactionLevel() > 0, 403);
        if (self::reserved($row)) {
            return;
        }
        DB::table('settings')->insert([
            'key' => self::PENDING.$row->id,
            'value' => IntegrityKey::mac(self::PENDING.$row->id, $row->seal),
        ]);
        AdminAudit::cli('admin:invitation-login', 'admin.invitation.password_login', 'admin_invitation',
            $row->id, null, 'success', 'password_login', ['maker_id' => $row->maker_id]);
    }

    // Hanya pembuat akun yang bisa menetapkan sandi setelah kode email kedaluwarsa.
    public static function reserved(object $row): bool
    {
        if (! $row->approved_at || ! $row->seal || ! $row->code_hash || $row->used_at || $row->revoked_at) {
            return false;
        }
        $key = self::PENDING.$row->id;

        return IntegrityKey::verify($key, $row->seal, DB::table('settings')->where('key', $key)->value('value'));
    }

    /** Gunakan baris yang sudah dikunci dan divalidasi sebelum kode dikonsumsi. */
    public static function activate(object $row, User $user): bool
    {
        if (DB::transactionLevel() < 1 || ! self::reserved($row) || ! $user->isAdmin() || $user->email !== $row->email || $user->hasTwoFactor()) {
            return false;
        }
        $consumed = DB::table('settings')->where('key', self::PENDING.$row->id)->delete();
        if ($consumed !== 1) {
            return false;
        }
        $key = self::ACTIVE.$user->id;
        DB::table('settings')->insert(['key' => $key, 'value' => IntegrityKey::mac($key, $user->email)]);

        return true;
    }

    public static function allowed(User $user): bool
    {
        if (! $user->isAdmin() || $user->hasTwoFactor()) {
            return false;
        }
        $key = self::ACTIVE.$user->id;

        return IntegrityKey::verify($key, $user->email, DB::table('settings')->where('key', $key)->value('value'));
    }

    /** Memasang autentikator menutup izin secara permanen, termasuk setelah reset. */
    public static function end(User $user): void
    {
        DB::table('settings')->where('key', self::ACTIVE.$user->id)->delete();
    }

    public static function sessionProof(User $user): string
    {
        return IntegrityKey::mac(self::SESSION_KEY, [$user->id, $user->email, $user->getAuthPassword()]);
    }
}
