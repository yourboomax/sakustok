<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\H2hPricing;
use App\Support\DepositActivation;
use Illuminate\Support\Facades\DB;

final class BinanceSettings
{
    private const KEY = 'binance_quote_settings';

    /** Tujuan pembayaran dan daftar akun berada di konfigurasi privat, terpisah dari izin mengatur kurs. */
    public static function options(bool $lock = false): ?array
    {
        $raw = DB::table('settings')->where('key', self::KEY)->when($lock, fn ($q) => $q->sharedLock())->value('value');
        if ($raw !== null) {
            $data = json_decode($raw, true);
        } else {
            try {
                $data = [
                    'paused' => false,
                    'minutes' => filter_var(config('binance.minutes'), FILTER_VALIDATE_INT),
                    'bps' => H2hPricing::points((string) config('binance.spread')),
                ];
            } catch (H2hException) {
                return null;
            }
        }
        if (! is_bool($data['paused'] ?? null) || ! is_int($data['minutes'] ?? null)
            || $data['minutes'] < 5 || $data['minutes'] > 180 || ! is_int($data['bps'] ?? null)
            || $data['bps'] < 0 || $data['bps'] > 2000) {
            return null;
        }

        return ['paused' => $data['paused'], 'minutes' => $data['minutes'], 'bps' => $data['bps']];
    }

    public static function forAdmin(User $actor): array
    {
        abort_unless($actor->isAdmin(), 403);
        $rules = self::options();
        $market = app(BinanceRate::class)->cached();
        $id = trim((string) config('binance.pay_id'));
        $example = $market && $rules ? BinanceRate::decimal(BinanceRate::cents(BinancePay::MINIMUM, $market['rate'], $rules['bps'])) : null;

        return [
            'paused' => $rules['paused'] ?? true, 'minutes' => $rules['minutes'] ?? null,
            'spread' => $rules ? H2hPricing::percent($rules['bps']) : null,
            'configured' => BinancePay::configured(), 'account' => trim((string) config('binance.account')),
            'id' => $id === '' ? '' : '••••'.substr($id, -4),
            'market' => $market ? [
                'source' => $market['source'], 'at' => now()->setTimestamp($market['at'])->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB',
                'price' => 'Rp'.number_format(intdiv($market['rate'], 10000), 0, ',', '.').','.str_pad((string) ($market['rate'] % 10000), 4, '0', STR_PAD_LEFT),
            ] : null,
            'example' => $example,
        ];
    }

    public static function save(User $admin, bool $paused, int $minutes, string $percent, string $reason): void
    {
        $bps = H2hPricing::points($percent);
        if ($minutes < 5 || $minutes > 180 || $bps > 2000 || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 200) {
            throw new H2hException('23', 'Periksa durasi, penyesuaian kurs dan alasan perubahan.');
        }
        DB::transaction(function () use ($admin, $paused, $minutes, $bps, $reason) {
            AdminAudit::authorize($admin);
            DB::table('settings')->where('key', DepositActivation::SETTING)->lockForUpdate()->first();
            $before = self::options(lock: true);
            $next = compact('paused', 'minutes', 'bps');
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($next, JSON_THROW_ON_ERROR)]);
            AdminAudit::record($admin, 'deposit.binance.settings', 'settings', 0, $before ?? [], $next + ['reason' => $reason]);
        }, 3);
    }
}
