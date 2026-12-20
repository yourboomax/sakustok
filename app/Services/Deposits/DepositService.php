<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Models\User;
use App\Services\H2hException;
use App\Services\TradingMode;
use App\Services\WalletService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DepositService
{
    public function __construct(private WalletService $wallet, private TripayDriver $tripay) {}

    private function environment(): string
    {
        $environment = TradingMode::guard();
        if (($environment !== 'live' && ! app()->runningUnitTests()) || ($environment === 'live') !== (config('h2h.tripay.live') === true)) {
            throw new H2hException('99', 'Mode pembayaran tidak sesuai.', 503);
        }

        return $environment;
    }

    public function create(User $user, array $input): ?string
    {
        if (! $user->hasVerifiedEmail() || $user->isFrozen()) {
            throw new H2hException('13', 'Akun belum dapat mengisi saldo.', 403);
        }
        if (! TradingMode::depositsEnabled()) {
            throw new H2hException('99', 'Deposit belum tersedia.', 503);
        }
        $environment = $this->environment();
        $testPayment = $environment === 'mock' && app()->runningUnitTests();
        $deposit = Deposit::create([
            'merchant_ref' => 'DEP'.Str::ulid(), 'user_id' => $user->id, 'environment' => $environment,
            'method' => $input['method'], 'amount' => (int) $input['amount'], 'expired_at' => now()->addHour(),
            'gateway_ref' => $testPayment ? 'MOCK'.Str::ulid() : null, 'status' => 'unpaid', 'fee' => 0,
        ]);
        if ($testPayment) {
            $this->callback([
                'reference' => $deposit->gateway_ref, 'merchant_ref' => $deposit->merchant_ref,
                'total_amount' => $deposit->amount, 'fee_customer' => 0, 'amount_received' => $deposit->amount,
                'payment_method_code' => $deposit->method, 'status' => 'PAID', 'paid_at' => now()->timestamp,
            ]);

            return null;
        }
        try {
            $data = $this->tripay->create($deposit, $user);
        } catch (H2hException $error) {
            $deposit->update(['needs_review' => true]);
            throw $error;
        }
        $deposit->update(['gateway_ref' => $data['reference'], 'fee' => $data['fee_customer'], 'checkout_url' => $data['checkout_url']]);

        return $data['checkout_url'];
    }

    /**
     * Tautan bayar ulang hanya untuk deposit yang masih menunggu pembayaran milik member ini.
     * Tagihan tidak dibuat baru; pembayaran lama tetap diverifikasi oleh callback.
     */
    public function checkoutUrl(User $user, Deposit $deposit): string
    {
        if ($user->isFrozen()) {
            throw new H2hException('13', 'Akun belum dapat mengisi saldo.', 403);
        }
        if ($deposit->user_id !== $user->id || $deposit->status !== 'unpaid' || $deposit->needs_review
            || ! $deposit->checkout_url || $deposit->expired_at->lte(now())) {
            throw new H2hException('23', 'Tagihan ini tidak bisa dibayar lagi. Buat deposit baru.', 409);
        }
        if ($deposit->environment !== TradingMode::guard()) {
            throw new H2hException('23', 'Tagihan ini dibuat di mode lain. Buat deposit baru.', 409);
        }
        // Jangan pernah mengalihkan ke alamat dari basis data yang bukan halaman pembayaran resmi.
        if (! str_starts_with($deposit->checkout_url, 'https://tripay.co.id/')) {
            throw new H2hException('23', 'Tautan pembayaran tidak valid. Buat deposit baru.', 409);
        }

        return $deposit->checkout_url;
    }

    public function callback(array $data): void
    {
        $environment = $this->environment();
        DB::transaction(function () use ($data, $environment) {
            $deposit = Deposit::where('merchant_ref', $data['merchant_ref'])->lockForUpdate()->first();
            if (! $deposit || $deposit->environment !== $environment || ! $deposit->gateway_ref
                || $deposit->gateway_ref !== $data['reference'] || $deposit->merchant_ref !== $data['merchant_ref']) {
                throw new H2hException('23', 'Referensi deposit tidak sesuai.', 409);
            }
            $this->settle($deposit, $data);
        }, 3);
    }

    public function reconcile(Deposit $snapshot, TripayDetail $driver, bool $preview): string
    {
        $evidence = $driver->read($snapshot);

        return DB::transaction(function () use ($snapshot, $driver, $evidence, $preview) {
            $row = Deposit::lockForUpdate()->findOrFail($snapshot->id);
            if (! $driver->enabled() || $row->environment !== 'live' || $row->check_count !== $snapshot->check_count) {
                return 'skipped';
            }
            $user = $row->user()->lockForUpdate()->first();
            $problem = is_string($evidence) ? $evidence : null;
            if (! $problem && (! $user || $user->isFrozen() || ! $user->hasVerifiedEmail()
                || $user->role !== 'member' || $user->email !== $evidence['customer_email'])) {
                $problem = 'account';
            }
            foreach (['user_id', 'merchant_ref', 'gateway_ref', 'amount', 'fee', 'method', 'expired_at'] as $field) {
                if ($row->getRawOriginal($field) !== $snapshot->getRawOriginal($field)) {
                    $problem = 'changed';
                }
            }
            if ($row->status === 'unpaid' && ($row->paid_at || DB::table('balance_mutations')
                ->where('reference_type', 'deposit')->where('reference_id', $row->id)->exists())) {
                $problem = 'ledger';
            }
            $result = $problem ?? strtolower($evidence['status']);
            if ($preview) {
                return ($problem || $row->needs_review || ($result === 'paid' && $row->expired_at->lte(now()))
                    || ($row->status !== 'unpaid' && $result !== $row->status) ? 'review-' : 'remote-').$result;
            }
            if ($row->status === 'unpaid' && $row->expired_at->lte(now())) {
                $row->update(['status' => 'expired']);
            }
            if ($problem) {
                if (! in_array($problem, ['network', 'unavailable'], true) || $row->check_count >= 2) {
                    $row->needs_review = true;
                }
            } elseif ($result !== 'unpaid') {
                $this->settle($row, $evidence);
            } elseif ($row->status !== 'unpaid' && $row->status !== 'expired') {
                $row->needs_review = true;
            }
            if ($row->check_count >= 14 && $row->status === 'unpaid') {
                $row->needs_review = true;
            }
            $result = ($row->needs_review ? 'review-' : '').$result;
            $row->update(['checked_at' => now(), 'check_count' => $row->check_count + 1, 'check_result' => $result]);

            return $result;
        }, 3);
    }

    private function settle(Deposit $deposit, array $data): void
    {
        if ($data['payment_method_code'] !== $deposit->method || $data['total_amount'] !== $deposit->amount + $deposit->fee
            || $data['fee_customer'] !== $deposit->fee || $data['status'] === 'REFUND') {
            $deposit->update(['needs_review' => true]);

            return;
        }
        if ($deposit->status !== 'unpaid') {
            if (strtolower($data['status']) !== $deposit->status) {
                $deposit->update(['needs_review' => true]);
            }

            return;
        }
        if ($deposit->expired_at->lte(now()) || ($data['paid_at'] ?? 0) >= $deposit->expired_at->timestamp) {
            $deposit->update(['status' => 'expired', 'needs_review' => $deposit->needs_review || $data['status'] === 'PAID']);

            return;
        }
        if ($data['status'] === 'PAID') {
            // Biaya harus dibebankan ke pelanggan, bukan mengurangi dana penjamin saldo.
            if ($data['amount_received'] !== $deposit->amount || $deposit->needs_review) {
                $deposit->update(['needs_review' => true]);

                return;
            }
            $deposit->update(['status' => 'paid', 'paid_at' => Carbon::createFromTimestampUTC($data['paid_at'])]);
            $this->wallet->creditDeposit($deposit->user_id, $deposit->id, $deposit->amount);
        } else {
            $deposit->update(['status' => strtolower($data['status'])]);
        }
    }

    public function expire(): void
    {
        Deposit::where('status', 'unpaid')->where('expired_at', '<=', now())->update(['status' => 'expired']);
    }
}
