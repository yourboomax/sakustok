<?php

namespace App\Console\Commands;

use App\Models\Balance;
use App\Models\User;
use App\Services\AdminAudit;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class CreateAdminCommand extends Command
{
    protected $signature = 'sakustok:admin:create';

    protected $description = 'Buat akun admin baru melalui terminal tanpa mengubah akun lama.';

    public function handle(): int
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
        try {
            DB::transaction(function () use ($name, $email, $password) {
                $user = new User;
                $user->forceFill([
                    'name' => $name, 'email' => $email, 'password' => $password,
                    'role' => 'admin', 'status' => 'active', 'email_verified_at' => now(),
                ])->save();
                Balance::firstOrCreate(['user_id' => $user->id]);
                AdminAudit::record($user, 'admin.provisioned', 'user', $user->id, [], ['source' => 'interactive-cli']);
            });
        } catch (UniqueConstraintViolationException) {
            $this->error('Email sudah terdaftar. Akun lama tidak diubah.');

            return self::FAILURE;
        }
        $this->info('Admin dibuat. Masuk melalui /admin.');

        return self::SUCCESS;
    }
}
