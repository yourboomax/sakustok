<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\H2hPricing;
use App\Support\DepositActivation;
use Illuminate\Support\Facades\DB;

final readonly class DepositTariff
{
    public const MAX_ADMIN = 10000;

    public const MAX_BPS = 1000;

    private const KEY = 'deposit_service_tariff';

    private function __construct(public int $admin, public int $bps, public bool $unique = false)
    {
        if ($admin < 0 || $admin > self::MAX_ADMIN || $bps < 0 || $bps > self::MAX_BPS) {
            throw new H2hException('23', 'Biaya admin maksimal Rp10.000 dan potongan maksimal 10%.');
        }
    }

    public static function withoutFees(): self
    {
        return new self(0, 0);
    }

    /** Satu tarif layanan untuk semua metode TriPay, terpisah dari biaya pemrosesan merchant. */
    public static function current(bool $lock = false): self
    {
        $raw = DB::table('settings')->where('key', self::KEY)->when($lock, fn ($q) => $q->sharedLock())->value('value');
        if ($raw === null) {
            return self::withoutFees();
        }
        $data = json_decode($raw, true);
        if (! is_int($data['admin'] ?? null) || ! is_int($data['bps'] ?? null)
            || (array_key_exists('unique', $data) && ! is_bool($data['unique']))) {
            throw new H2hException('99', 'Tarif deposit perlu diperiksa admin.', 503);
        }

        return new self($data['admin'], $data['bps'], $data['unique'] ?? false);
    }

    public static function configure(User $actor, int $admin, string $percent, string $reason, bool $unique = false): void
    {
        $next = new self($admin, H2hPricing::points($percent), $unique);
        DB::transaction(function () use ($actor, $next, $reason) {
            AdminAudit::authorize($actor);
            DB::table('settings')->where('key', DepositActivation::SETTING)->lockForUpdate()->first();
            DB::table('settings')->insertOrIgnore(['key' => self::KEY, 'value' => '{"admin":0,"bps":0}']);
            $before = self::current(lock: true);
            DB::table('settings')->where('key', self::KEY)->update(['value' => json_encode($next, JSON_THROW_ON_ERROR)]);
            AdminAudit::record($actor, 'deposit.tariff.updated', 'settings', 0, (array) $before, (array) $next + ['reason' => $reason]);
        }, 3);
    }

    public function percent(): string
    {
        return rtrim(rtrim(H2hPricing::percent($this->bps), '0'), ',');
    }

    public function deduction(int $nominal): int
    {
        if ($nominal < 1 || $nominal > 10_000_000) {
            throw new H2hException('23', 'Nominal deposit di luar batas.');
        }

        return intdiv($nominal * $this->bps + 5000, 10000);
    }
}
