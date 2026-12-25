<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\TwoFactorGate;
use Illuminate\Console\Command;

/**
 * Pemulihan akun admin yang kehilangan autentikator dan kode pemulihan. Bukan jalan pintas 2FA:
 * admin lain harus membuktikan autentikatornya sendiri, dan akun yang dipulihkan tetap terkunci dari
 * panel admin sampai memasang autentikator baru dengan kata sandinya.
 */
class ResetAdminTwoFactor extends Command
{
    protected $signature = 'admin:2fa-reset {email : Admin yang kehilangan autentikator} {--approver= : Email admin lain yang menyetujui} {--reason= : Alasan, 5 sampai 200 karakter}';

    protected $description = 'Hapus 2FA satu admin dengan persetujuan kode autentikator admin lain';

    public function handle(TwoFactorGate $gate): int
    {
        $target = User::where('role', 'admin')->whereRaw('LOWER(email) = ?', [strtolower(trim($this->argument('email')))])->first();
        $approver = User::where('role', 'admin')->whereRaw('LOWER(email) = ?', [strtolower(trim((string) $this->option('approver')))])->first();
        $reason = trim((string) $this->option('reason'));
        if (! $target?->hasTwoFactor() || ! $approver || $approver->is($target) || mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
            AdminAudit::cli($this->getName(), 'account.two_factor_reset_denied', 'user', $target?->id ?? 0, null, 'denied', 'invalid_request');
            $this->error('Isi admin tujuan yang memakai 2FA, --approver admin lain yang berbeda, dan --reason 5 sampai 200 karakter.');

            return self::FAILURE;
        }
        $code = (string) $this->secret('Kode autentikator admin yang menyetujui', false);
        try {
            $gate->resetAdmin($target, $approver, $reason, $code);
        } catch (H2hException $error) {
            AdminAudit::cli($this->getName(), 'account.two_factor_reset_denied', 'user', $target->id, null, 'denied', $error->reason,
                ['claimed_actor' => $approver->id]);
            $this->error($error->getMessage().' Tidak ada yang diubah.');

            return self::FAILURE;
        }
        $this->info('2FA dihapus. Admin wajib masuk dan memasang autentikator baru sebelum memakai panel.');

        return self::SUCCESS;
    }
}
