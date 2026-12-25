<?php

namespace App\Console\Commands;

use App\Models\Balance;
use App\Models\User;
use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\TwoFactorFailed;
use App\Services\TwoFactorGate;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class CreateAdminCommand extends Command
{
    protected $signature = 'sakustok:admin:create {--actor= : ID pengaju, wajib bila sudah ada dua admin}';

    protected $description = 'Buat akun admin baru melalui terminal tanpa mengubah akun lama.';

    public function handle(TwoFactorGate $gate): int
    {
        if (! $this->input->isInteractive()) {
            $this->denied('interactive_required');
            $this->error('Gunakan terminal interaktif.');

            return self::FAILURE;
        }
        $name = trim((string) $this->ask('Nama admin'));
        $email = strtolower(trim((string) $this->ask('Email admin')));
        if ($name === '' || mb_strlen($name) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $this->denied('invalid_identity');
            $this->error('Nama atau alamat email tidak valid.');

            return self::FAILURE;
        }
        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->denied('email_taken');
            $this->error('Email sudah terdaftar. Gunakan akun baru khusus admin.');

            return self::FAILURE;
        }
        $password = (string) $this->secret('Kata sandi admin baru (14–72 byte)', false);
        if (strlen($password) < 14 || strlen($password) > 72 || ! hash_equals($password, (string) $this->secret('Ulangi kata sandi', false))) {
            $this->denied('password_invalid');
            $this->error('Kata sandi tidak sesuai.');

            return self::FAILURE;
        }
        if (! $this->confirm('Anda sudah memverifikasi kepemilikan email dan menyetujui pembuatan admin?', false)) {
            $this->denied('cancelled');
            $this->info('Tidak ada perubahan.');

            return self::SUCCESS;
        }
        $admin = $maker = null;
        $count = User::where('role', 'admin')->count();
        if ($count > 0) {
            $address = strtolower(trim((string) $this->ask('Email admin pemberi izin')));
            $admin = filter_var($address, FILTER_VALIDATE_EMAIL) && $address !== $email
                ? User::whereRaw('LOWER(email) = ?', [$address])->where('role', 'admin')->first() : null;
            if (! $admin?->isAdmin() || ! $admin->hasTwoFactor()) {
                $this->denied('invalid_approver');
                $this->error('Gunakan email admin pemberi izin yang berbeda, aktif, terverifikasi dan memakai 2FA.');

                return self::FAILURE;
            }
        }
        if ($count >= 2 || $this->option('actor') !== null) {
            $id = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $maker = $id ? User::find($id) : null;
            if (! $maker?->isAdmin() || ! $maker->hasTwoFactor() || ! $admin || $maker->is($admin)) {
                $this->denied('invalid_maker');
                $this->error('Isi --actor dengan ID admin aktif ber-2FA yang berbeda dari pemberi izin.');

                return self::FAILURE;
            }
        }
        $makerCode = $maker ? (string) $this->secret('Kode autentikator pengaju', false) : null;
        $otp = $admin ? (string) $this->secret('Kode autentikator admin', false) : null;
        try {
            $checking = null;
            $work = function () use (&$checking, $name, $email, $password, $admin, $otp, $gate, $maker, $makerCode, $count) {
                DB::table('settings')->insertOrIgnore(['key' => 'admin_provision_lock', 'value' => '1']);
                DB::table('settings')->where('key', 'admin_provision_lock')->lockForUpdate()->firstOrFail();
                // Serialkan bootstrap dan kunci pelaku menurut ID agar dua pengajuan tidak saling menunggu.
                $admins = User::where('role', 'admin')->orderBy('id')->lockForUpdate()->get();
                if ($admins->count() !== $count) {
                    throw new H2hException('13', 'Daftar admin berubah. Ulangi pengajuan.', 409);
                }
                foreach (array_filter([$maker, $admin]) as $actor) {
                    $locked = $admins->find($actor->id);
                    if (! $locked?->isAdmin() || ! $locked->hasTwoFactor() || $locked->email !== $actor->email) {
                        throw new H2hException('13', 'Admin tidak lagi memenuhi persyaratan.', 403);
                    }
                }
                if ($maker) {
                    $checking = $maker->id;
                    $gate->consume($checking, $makerCode);
                }
                if ($admin) {
                    $checking = $admin->id;
                    $gate->consume($checking, $otp);
                }
                $user = new User;
                $user->forceFill([
                    'name' => $name, 'email' => $email, 'password' => $password,
                    'role' => 'admin', 'status' => 'active', 'email_verified_at' => now(),
                ])->save();
                Balance::firstOrCreate(['user_id' => $user->id]);
                AdminAudit::cli($this->getName(), 'admin.provisioned', 'user', $user->id, $admin?->id, 'success',
                    'interactive_confirmation', ['bootstrap' => $admin === null, 'maker_id' => $maker?->id, 'approver_id' => $admin?->id]);
            };
            foreach (array_filter([$maker, $admin]) as $actor) {
                $gate->ensureNotLimited($actor->id);
            }
            DB::transaction($work, 3);
        } catch (H2hException $error) {
            if ($error instanceof TwoFactorFailed) {
                $gate->failed($checking, 'provision');
            }
            $this->denied($error->reason);
            $this->error($error->getMessage());

            return self::FAILURE;
        } catch (UniqueConstraintViolationException) {
            $this->denied('email_taken');
            $this->error('Email sudah terdaftar. Akun lama tidak diubah.');

            return self::FAILURE;
        }
        $this->info('Admin dibuat. Masuk melalui /admin.');

        return self::SUCCESS;
    }

    private function denied(string $reason): void
    {
        AdminAudit::cli($this->getName(), 'admin.provision_denied', 'user', 0, null, 'denied', $reason);
    }
}
