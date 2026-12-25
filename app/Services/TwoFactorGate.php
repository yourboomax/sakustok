<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Pemakaian kode dua langkah: sekali pakai, dibatasi per akun dan per IP, dan kegagalannya dicatat.
 *
 * Kode TOTP diterima hanya bila langkah waktunya lebih baru dari two_factor_last_step. Langkah itu
 * diperbarui di bawah kunci eksklusif baris akun, di transaksi yang sama dengan tindakannya, sehingga
 * dari dua permintaan bersamaan dengan kode sama hanya satu yang berhasil. Bila tindakan dibatalkan,
 * pemakaian kode ikut dibatalkan karena tidak ada yang terjadi.
 */
class TwoFactorGate
{
    public const MAX_PER_ACCOUNT = 5;

    public const MAX_PER_IP = 20;

    private const DECAY = 300;

    public function __construct(private TwoFactorService $totp) {}

    /**
     * Jalankan $work di satu transaksi. $work wajib memanggil consume() pada akun yang dikunci.
     * Kegagalan kode dicatat sesudah transaksi dibatalkan, agar catatannya tidak ikut hilang.
     */
    public function transaction(int $userId, string $context, Closure $work): mixed
    {
        return $this->guard($userId, $context, fn () => DB::transaction($work, 3));
    }

    /** Pembatas dan pencatatan untuk alur yang mengelola transaksinya sendiri. */
    public function guard(int $userId, string $context, Closure $work): mixed
    {
        $this->ensureNotLimited($userId);
        try {
            return $work();
        } catch (TwoFactorFailed $error) {
            $this->failed($userId, $context);

            throw $error;
        }
    }

    /**
     * Ubah akun sendiri di bawah kunci baris. Peran dari baris terkunci yang menentukan apakah kode,
     * pembatas dan pencatatan 2FA berlaku, bukan peran yang dimuat sesi sebelum kunci diperoleh.
     */
    public function accountChange(Request $request, Closure $change): User
    {
        $id = $request->user()->id;
        $work = function () use ($request, $change, $id) {
            $user = User::lockForUpdate()->findOrFail($id);
            if ($user->role === 'admin') {
                if ($this->limited($id)) {
                    throw $this->limitError();
                }
                if (! Hash::check((string) $request->input('current_password'), $user->password)) {
                    throw ValidationException::withMessages(['current_password' => 'Kata sandi tidak cocok.']);
                }
                $otp = $request->input('otp');
                $this->consume($id, is_string($otp) ? $otp : null);
            }
            $change($user);

            return $user;
        };
        try {
            return DB::transaction($work, 3);
        } catch (H2hException $error) {
            // Dicatat sesudah transaksi dibatalkan, agar catatannya tidak ikut hilang.
            if ($error instanceof TwoFactorFailed) {
                $this->failed($id, 'account');
            } elseif ($error->http === 429) {
                $this->event('auth.two_factor_limited', $id, 429);
            }

            throw ValidationException::withMessages(['otp' => $error->getMessage()]);
        }
    }

    public function changePassword(Request $request, string $password): User
    {
        return $this->accountChange($request, function (User $user) use ($password) {
            $user->update(['password' => Hash::make($password)]);
            if ($user->role === 'admin') {
                $user->revokeAdminSessions();
                DB::table('security_events')->insert([
                    'event' => 'auth.admin_password_changed', 'user_id' => $user->id, 'created_at' => now(),
                ]);
            }
        });
    }

    public function resetAdmin(User $target, User $approver, string $reason, string $code): void
    {
        if ($target->is($approver) || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 200) {
            throw new H2hException('13', 'Pilih admin berbeda dan isi alasan yang valid.', 403);
        }
        $this->transaction($approver->id, 'reset', function () use ($approver, $target, $reason, $code) {
            // Urutan kunci akun menaik, sama dengan ApprovalService.
            foreach ($approver->id < $target->id ? [$approver, $target] : [$target, $approver] as $user) {
                User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            }
            if (! ActiveAccount::lock($approver->id, exclusive: true)->isAdmin()) {
                throw new H2hException('13', 'Admin yang menyetujui tidak aktif.', 403);
            }
            $this->consume($approver->id, $code);
            $locked = User::where('role', 'admin')->lockForUpdate()->find($target->id);
            if (! $locked?->hasTwoFactor()) {
                throw new H2hException('13', 'Akun sudah direset.', 409);
            }
            $locked->revokeAdminSessions();
            app(CredentialService::class)->revokeForAdminReset($locked, $approver);
            $locked->forceFill([
                'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
            ])->save();
            DB::table('security_events')->insert(['event' => 'auth.two_factor_reset', 'user_id' => $target->id, 'created_at' => now()]);
            AdminAudit::cli('admin:2fa-reset', 'account.two_factor_reset', 'user', $target->id, $approver->id, 'success', $reason);
        });
    }

    /**
     * Panggil di dalam transaksi. Mengunci akun secara eksklusif lalu memakai satu kode TOTP.
     * Akun tanpa 2FA selalu ditolak.
     */
    public function consume(int $userId, ?string $code): void
    {
        $user = User::query()->whereKey($userId)->lockForUpdate()
            ->first(['id', 'two_factor_secret', 'two_factor_confirmed_at', 'two_factor_last_step']);
        $step = $user?->hasTwoFactor() && $code !== null
            ? $this->totp->step((string) $user->two_factor_secret, $code, (int) $user->two_factor_last_step) : null;
        if ($step === null) {
            throw new TwoFactorFailed('13', 'Kode autentikator tidak valid atau sudah dipakai. Tunggu kode berikutnya.', 403);
        }
        // Baris sudah dikunci. Syarat ulang ini menjaga aturan yang sama di basis data tanpa kunci baris.
        if (User::query()->toBase()->where('id', $userId)->where(fn ($query) => $query->whereNull('two_factor_last_step')
            ->orWhere('two_factor_last_step', '<', $step))->update(['two_factor_last_step' => $step]) !== 1) {
            throw new TwoFactorFailed('13', 'Kode autentikator sudah dipakai. Tunggu kode berikutnya.', 403);
        }
    }

    /** Pakai satu kode pemulihan secara atomik. Panggil di dalam transaksi. */
    public function consumeRecovery(int $userId, string $code): bool
    {
        $user = User::query()->whereKey($userId)->lockForUpdate()->first(['id', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
        $codes = $user?->two_factor_recovery_codes ?? [];
        $hash = hash('sha256', strtoupper($code));
        $left = array_values(array_filter($codes, fn (string $stored) => ! hash_equals($stored, $hash)));
        if (! $user?->hasTwoFactor() || count($left) === count($codes)) {
            return false;
        }
        $user->forceFill(['two_factor_recovery_codes' => $left])->save();

        return true;
    }

    public function ensureNotLimited(int $userId): void
    {
        if ($this->limited($userId)) {
            $this->event('auth.two_factor_limited', $userId, 429);

            throw $this->limitError();
        }
    }

    private function limited(int $userId): bool
    {
        return RateLimiter::tooManyAttempts($this->accountKey($userId), self::MAX_PER_ACCOUNT)
            || RateLimiter::tooManyAttempts($this->ipKey(), self::MAX_PER_IP);
    }

    private function limitError(): H2hException
    {
        return new H2hException('29', 'Terlalu banyak kode salah. Coba lagi dalam beberapa menit.', 429);
    }

    public function failed(int $userId, string $context): void
    {
        RateLimiter::hit($this->accountKey($userId), self::DECAY);
        RateLimiter::hit($this->ipKey(), self::DECAY);
        $this->event('auth.two_factor_failed.'.$context, $userId, 403);
    }

    private function event(string $event, int $userId, int $status): void
    {
        DB::table('security_events')->insert([
            'event' => $event, 'user_id' => $userId, 'ip' => request()->ip(), 'http_status' => $status, 'created_at' => now(),
        ]);
    }

    private function accountKey(int $userId): string
    {
        return '2fa:user:'.$userId;
    }

    private function ipKey(): string
    {
        return '2fa:ip:'.request()->ip();
    }
}
