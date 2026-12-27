<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\ActiveAccount;
use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\TradingMode;
use App\Support\DepositActivation;
use App\Support\DepositQuota;
use Illuminate\Support\Facades\DB;

/**
 * Menyalakan atau mematikan penerbitan tagihan baru.
 *
 * Hanya admin aktif yang boleh mengubah saklar ini; setiap perubahan dicatat di
 * audit_logs dengan nilai sebelum dan sesudah. Member biasa tidak punya rute ke sini
 * dan tidak pernah melihat kontrolnya.
 */
class DepositActivationService
{
    public function status(): array
    {
        $issue = TradingMode::depositOpeningIssue();

        return [
            'activated' => TradingMode::depositActivated(),
            'gateway_ready' => TradingMode::depositGatewayReady(),
            'enabled' => $issue === null,
            'binance_enabled' => BinancePay::accepting(),
            'issue' => $issue,
            'mode' => TradingMode::current(),
            'quota' => DepositQuota::limit(config('h2h.tripay.max_active_invoices')),
        ];
    }

    public function set(User $actor, bool $activate, string $reason): void
    {
        if (! $actor->isAdmin()) {
            throw new H2hException('13', 'Hanya admin aktif yang boleh mengubah aktivasi deposit.', 403);
        }
        if (trim($reason) === '' || mb_strlen($reason) > 200) {
            throw new H2hException('23', 'Alasan aktivasi deposit wajib diisi (maksimal 200 karakter).');
        }
        DB::transaction(function () use ($actor, $activate, $reason) {
            $actor = ActiveAccount::lock($actor->id);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Hanya admin aktif yang boleh mengubah aktivasi deposit.', 403);
            }
            DB::table('settings')->insertOrIgnore(['key' => DepositActivation::SETTING, 'value' => DepositActivation::OFF]);
            DB::table('settings')->where('key', DepositActivation::SETTING)->lockForUpdate()->first();
            $before = ['activated' => TradingMode::depositActivated(), 'enabled' => TradingMode::depositsEnabled()];
            if ($activate && ! TradingMode::depositGatewayReady()) {
                throw new H2hException('99', 'Deposit belum bisa dinyalakan: mode atau kredensial pembayaran belum siap.', 503);
            }
            DB::table('settings')->where('key', DepositActivation::SETTING)->update([
                'value' => $activate ? DepositActivation::ON : DepositActivation::OFF,
            ]);
            AdminAudit::record($actor, $activate ? 'deposit.activated' : 'deposit.deactivated', 'settings', 0, $before,
                ['activated' => TradingMode::depositActivated(), 'enabled' => TradingMode::depositsEnabled(), 'reason' => $reason]);
        }, 3);
    }
}
