<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ActiveAccount;
use App\Services\H2hException;
use App\Services\TwoFactorGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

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
        $target = User::where('role', 'admin')->where('email', $this->argument('email'))->first();
        $approver = User::where('role', 'admin')->where('email', (string) $this->option('approver'))->first();
        $reason = trim((string) $this->option('reason'));
        if (! $target?->hasTwoFactor() || ! $approver || $approver->is($target) || mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
            $this->error('Isi admin tujuan yang memakai 2FA, --approver admin lain yang berbeda, dan --reason 5 sampai 200 karakter.');

            return self::FAILURE;
        }
        $code = (string) $this->secret('Kode autentikator admin yang menyetujui', false);
        try {
            $gate->transaction($approver->id, 'reset', function () use ($gate, $approver, $target, $reason, $code) {
                // Urutan kunci akun menaik, sama dengan ApprovalService.
                foreach ($approver->id < $target->id ? [$approver, $target] : [$target, $approver] as $user) {
                    User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                }
                if (! ActiveAccount::lock($approver->id, exclusive: true)->isAdmin()) {
                    throw new H2hException('13', 'Admin yang menyetujui tidak aktif.', 403);
                }
                $gate->consume($approver->id, $code);
                $locked = User::where('role', 'admin')->findOrFail($target->id);
                if (! $locked->hasTwoFactor()) {
                    throw new H2hException('13', 'Akun sudah direset.', 409);
                }
                $locked->revokeAdminSessions();
                $locked->forceFill([
                    'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
                ])->save();
                DB::table('security_events')->insert(['event' => 'auth.two_factor_reset', 'user_id' => $target->id, 'created_at' => now()]);
                DB::table('audit_logs')->insert(['actor_id' => $approver->id, 'action' => 'account.two_factor_reset', 'subject_type' => 'user',
                    'subject_id' => $target->id, 'after' => json_encode(['reason' => $reason, 'operator' => get_current_user()], JSON_THROW_ON_ERROR), 'created_at' => now()]);
            });
        } catch (H2hException $error) {
            $this->error($error->getMessage().' Tidak ada yang diubah.');

            return self::FAILURE;
        }
        $this->info('2FA dihapus. Admin wajib masuk dan memasang autentikator baru sebelum memakai panel.');

        return self::SUCCESS;
    }
}
