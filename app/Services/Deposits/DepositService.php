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
        if (($environment === 'live') !== (config('h2h.tripay.live') === true)) {
            throw new H2hException('99', 'Mode pembayaran tidak sesuai.', 503);
        }

        return $environment;
    }

    public function create(User $user, array $input): ?string
    {
        if (! $user->hasVerifiedEmail() || $user->isFrozen()) {
            throw new H2hException('13', 'Akun belum dapat mengisi saldo.', 403);
        }
        $environment = $this->environment();
        $demo = $environment === 'mock' && app()->environment('local', 'testing');
        $config = config('h2h.tripay');
        if (! $demo && (! $config['merchant'] || ! $config['key'] || ! $config['private_key'])) {
            throw new H2hException('99', 'Pembayaran belum dikonfigurasi.', 503);
        }
        $deposit = Deposit::create([
            'merchant_ref' => 'DEP'.Str::ulid(), 'user_id' => $user->id, 'environment' => $environment,
            'method' => $input['method'], 'amount' => (int) $input['amount'], 'expired_at' => now()->addHour(),
            'gateway_ref' => $demo ? 'MOCK'.Str::ulid() : null, 'status' => 'unpaid', 'fee' => 0,
        ]);
        if ($demo) {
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
        $deposit->update(['gateway_ref' => $data['reference'], 'fee' => $data['fee_customer']]);

        return $data['checkout_url'];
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
                $deposit->update(['status' => 'expired', 'needs_review' => $data['status'] === 'PAID']);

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
        }, 3);
    }

    public function expire(): void
    {
        Deposit::where('status', 'unpaid')->where('expired_at', '<=', now())->update(['status' => 'expired']);
    }
}
