<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Services\H2hException;
use App\Services\H2hPricing;

final readonly class DepositAmounts
{
    private function __construct(
        public int $nominal,
        public int $admin,
        public int $bps,
        public int $deduction,
        public int $customer,
        public int $merchant,
        public int $unique,
    ) {}

    public static function quote(DepositTariff $tariff, string $method, int $nominal, int $customer, int $merchant, int $unique): self
    {
        if (str_starts_with($method, 'QRIS') && $customer !== 0) {
            throw new H2hException('23', 'Biaya QRIS perlu diperiksa admin. Pilih metode lain.');
        }

        return self::calculate($tariff, $nominal, $customer, $merchant, $unique);
    }

    /** Kalkulator Sandbox dapat mengalokasikan biaya QRIS ke pelanggan. Tidak berlaku untuk deposit riil. */
    public static function sandbox(int $nominal, int $customer, int $merchant): self
    {
        return self::calculate(DepositTariff::withoutFees(), $nominal, $customer, $merchant, 0);
    }

    private static function calculate(DepositTariff $tariff, int $nominal, int $customer, int $merchant, int $unique): self
    {
        if ($unique < 0 || $unique > 999 || ($unique > 0) !== $tariff->unique) {
            throw new H2hException('23', 'Pengaturan kode unik berubah. Periksa kembali rincian deposit.', 409);
        }
        $amounts = new self($nominal, $tariff->admin, $tariff->bps, $tariff->deduction($nominal), $customer, $merchant, $unique);
        if ($amounts->credit() <= 0 || $customer < 0 || $customer > 10_000_000 || $merchant < 0 || $merchant >= $amounts->base()) {
            throw new H2hException('23', 'Rincian biaya tidak valid. Pilih metode lain atau hubungi admin.');
        }
        if ($amounts->total() > 10_000_000) {
            throw new H2hException('23', 'Total pembayaran melebihi Rp10.000.000. Kurangi nominal deposit.');
        }

        return $amounts;
    }

    /** Tagihan lama tidak memiliki quote. Nominalnya tetap dibaca agar callback dan rekonsiliasi dapat menyelesaikannya. */
    public static function stored(Deposit $deposit): ?self
    {
        $credit = $deposit->amount;
        $customer = $deposit->fee;
        $admin = $deposit->admin_fee ?? 0;
        $merchant = $deposit->merchant_fee ?? 0;
        $bps = $deposit->deduction_bps ?? 0;
        $deduction = $deposit->deduction ?? 0;
        $unique = $deposit->unique_code ?? 0;
        if ($deposit->quote_id === null) {
            if ($admin !== 0 || $merchant !== 0 || $bps !== 0 || $deduction !== 0 || $unique !== 0
                || $deposit->payment_data !== null || $deposit->terms_accepted_at !== null) {
                return null;
            }
        } elseif ($deposit->terms_accepted_at === null || $admin < 0 || $admin > DepositTariff::MAX_ADMIN
            || $credit < 1 || $credit > 10_000_000 || $deduction < 0 || $deduction > 10_000_000 - $credit
            || $bps < 0 || $bps > DepositTariff::MAX_BPS || $deduction !== intdiv(($credit + $deduction) * $bps + 5000, 10000)
            || $unique < 0 || $unique > 999 || $merchant < 0 || $merchant >= $credit + $deduction + $admin + $unique
            || $customer > 10_000_000 - $credit - $deduction - $admin - $unique
            || (str_starts_with($deposit->method, 'QRIS') && $customer !== 0)) {
            return null;
        }
        if (! is_int($credit) || $credit < 1 || ! is_int($customer) || $customer < 0 || $customer > PHP_INT_MAX - $credit) {
            return null;
        }

        return new self($credit + $deduction, $admin, $bps, $deduction, $customer, $merchant, $unique);
    }

    /** Nilai barang yang dikirim ke TriPay, sebelum biaya kanal untuk pelanggan. */
    public function base(): int
    {
        return $this->nominal + $this->admin + $this->unique;
    }

    public function total(): int
    {
        return $this->base() + $this->customer;
    }

    public function credit(): int
    {
        return $this->nominal - $this->deduction;
    }

    public function received(): int
    {
        return $this->base() - $this->merchant;
    }

    public function matches(array $data, string $totalField): bool
    {
        return ($data[$totalField] ?? null) === $this->total()
            && ($data['fee_customer'] ?? null) === $this->customer
            && ($data['fee_merchant'] ?? null) === $this->merchant
            && ($data['total_fee'] ?? null) === $this->customer + $this->merchant
            && ($data['amount_received'] ?? null) === $this->received();
    }

    public function columns(): array
    {
        return [
            'unique_code' => $this->unique, 'reserved_total' => $this->unique > 0 ? $this->total() : null,
            'amount' => $this->credit(), 'admin_fee' => $this->admin, 'fee' => $this->customer,
            'deduction' => $this->deduction, 'deduction_bps' => $this->bps, 'merchant_fee' => $this->merchant,
        ];
    }

    public function memberSummary(): array
    {
        return [
            'nominal' => $this->nominal, 'unique' => $this->unique, 'admin' => $this->admin, 'channel' => $this->customer,
            'percent' => rtrim(rtrim(H2hPricing::percent($this->bps), '0'), ','),
            'deduction' => $this->deduction, 'total' => $this->total(), 'credit' => $this->credit(),
        ];
    }
}
