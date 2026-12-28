<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Models\User;
use App\Services\WalletService;

final class DepositTracker
{
    /** Seperti callback, transisi status dan kredit sudah terbit dalam satu commit. Tidak memanggil gateway. */
    public function statuses(User $member, array $ids): array
    {
        return Deposit::where('user_id', $member->id)->whereIn('id', $ids)
            ->get(['id', 'method', 'manual_submitted_at', 'status', 'needs_review', 'expired_at'])
            ->map(fn (Deposit $bill) => ['id' => $bill->id, 'state' => self::state($bill)])->all();
    }

    public function watch(User $member, array $ids): array
    {
        $states = $this->statuses($member, $ids);

        return [
            'invoices' => $states,
            'balance' => in_array('paid', array_column($states, 'state'), true)
                ? app(WalletService::class)->amount($member->id) : null,
        ];
    }

    /** Daftar putih untuk pop-up member. Jangan kirim seluruh model atau respons gateway. */
    public function popup(User $member, int $id): array
    {
        $view = $this->invoice($member, $id);
        $bill = $view['bill'];

        return [
            'id' => $bill->id, 'reference' => $bill->merchant_ref,
            'state' => $view['state'], 'method' => $view['method'],
            'kind' => $view['kind'],
            ...($bill->method === BinancePay::METHOD && $view['canPay'] ? [
                'binance' => $view['binance'], 'submit' => route('deposits.binance', $bill),
            ] : []),
            'payment' => $view['paymentCode'], 'summary' => $view['summary'],
            'balance' => $view['balance'], 'remaining' => max(0, $bill->expired_at->timestamp - now()->timestamp),
            'details' => route('deposits.show', $bill),
        ];
    }

    public static function state(Deposit $bill): string
    {
        if ($bill->method === BinancePay::METHOD && $bill->status === 'unpaid' && $bill->manual_submitted_at) {
            return 'submitted';
        }
        if ($bill->needs_review) {
            return 'review';
        }

        return $bill->status === 'unpaid' && $bill->expired_at->lte(now()) ? 'expired' : $bill->status;
    }

    /** Gunakan nominal terkunci juga di riwayat, tanpa menyalin tujuan atau instruksi pembayaran. */
    public static function summary(Deposit $bill): ?array
    {
        $summary = DepositAmounts::stored($bill)?->memberSummary();
        if ($summary && ($fee = DepositPayment::cashier($bill)) !== null) {
            return $summary + ['cashier' => $fee, 'cash_total' => $summary['total'] + $fee];
        }
        if (! $summary || $bill->method !== BinancePay::METHOD) {
            return $summary;
        }
        $manual = BinancePay::invoice($bill);
        if (! $manual) {
            return null;
        }
        $summary['conversion'] = array_intersect_key($manual, array_flip(['usdt', 'rate', 'minutes']));

        return $summary;
    }

    public function invoice(User $member, int $id): array
    {
        $bill = Deposit::where('user_id', $member->id)->findOrFail($id);
        $state = self::state($bill);
        // Status akun bisa berubah saat menunggu gateway. Baca ulang pemilik sebelum menampilkan kode.
        $canPay = $state === 'unpaid' && ! $member->isFrozen() && app(DepositService::class)->canReopen(
            $bill->user()->firstOrFail(['id', 'role', 'status', 'email_verified_at']), $bill
        );

        return [
            'bill' => $bill,
            'kind' => TripayChannels::kind($bill->method),
            'state' => $state,
            'canPay' => $canPay,
            'paymentCode' => $canPay ? DepositPayment::read($bill) : null,
            'binance' => $canPay && $bill->method === BinancePay::METHOD ? BinancePay::invoice($bill) : null,
            'summary' => self::summary($bill),
            'balance' => app(WalletService::class)->amount($member->id),
            'method' => DepositMethods::label($bill->method),
        ];
    }
}
