<?php

namespace App\Console\Commands;

use App\Models\Balance;
use App\Models\User;
use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\TwoFactorGate;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class CreateAdminCommand extends Command
{
    protected $signature = 'sakustok:admin:create';

    protected $description = 'Buat akun admin baru melalui terminal tanpa mengubah akun lama.';

    public function handle(TwoFactorGate $gate): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Gunakan terminal interaktif.');

            return self::FAILURE;
        }
        $name = trim((string) $this->ask('Nama admin'));
        $email = strtolower(trim((string) $this->ask('Email admin')));
        if ($name === '' || mb_strlen($name) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $this->error('Nama atau alamat email tidak valid.');

            return self::FAILURE;
        }
        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $this->error('Email sudah terdaftar. Gunakan akun baru khusus admin.');

            return self::FAILURE;
        }
        $password = (string) $this->secret('Kata sandi admin baru (14–72 byte)', false);
        if (strlen($password) < 14 || strlen($password) > 72 || ! hash_equals($password, (string) $this->secret('Ulangi kata sandi', false))) {
            $this->error('Kata sandi tidak sesuai.');

            return self::FAILURE;
        }
        if (! $this->confirm('Anda sudah memverifikasi kepemilikan email dan menyetujui pembuatan admin?', false)) {
            $this->info('Tidak ada perubahan.');

            return self::SUCCESS;
        }
        $admin = null;
        if (User::where('role', 'admin')->exists()) {
            $admin = User::where('email', $this->ask('Email admin pemberi izin'))->where('role', 'admin')->first();
            if (! $admin?->isAdmin()) {
                AdminAudit::note(null, 'admin.provision_denied', 'user', 0, ['reason' => 'inactive_or_unknown']);

                return self::FAILURE;
            }
        }
        $otp = $admin ? (string) $this->secret('Kode autentikator admin', false) : null;
        try {
            $gate->transaction($admin?->id ?? 0, 'provision', function () use ($name, $email, $password, $admin, $otp, $gate) {
                // Baris kunci tersendiri, termasuk sebelum konfigurasi perdagangan pertama.
                DB::table('settings')->insertOrIgnore(['key' => 'admin_provision_lock', 'value' => '1']);
                DB::table('settings')->where('key', 'admin_provision_lock')->lockForUpdate()->firstOrFail();
                if ($admin) {
                    AdminAudit::authorize($admin, true);
                    $gate->consume($admin->id, $otp);
                } elseif (User::where('role', 'admin')->lockForUpdate()->exists()) {
                    throw new H2hException('13', 'Diperlukan izin admin aktif.', 403);
                }
                $user = new User;
                $user->forceFill([
                    'name' => $name, 'email' => $email, 'password' => $password,
                    'role' => 'admin', 'status' => 'active', 'email_verified_at' => now(),
                ])->save();
                Balance::firstOrCreate(['user_id' => $user->id]);
                AdminAudit::record($admin ?? $user, 'admin.provisioned', 'user', $user->id, [], ['source' => 'interactive-cli', 'bootstrap' => $admin === null]);
            });
        } catch (H2hException $error) {
            AdminAudit::note(null, 'admin.provision_denied', 'user', 0, ['claimed_actor' => $admin?->id, 'reason' => $error->reason]);
            $this->error($error->getMessage());

            return self::FAILURE;
        } catch (UniqueConstraintViolationException) {
            $this->error('Email sudah terdaftar. Akun lama tidak diubah.');

            return self::FAILURE;
        }
        $this->info('Admin dibuat. Masuk melalui /admin.');

        return self::SUCCESS;
    }
}
