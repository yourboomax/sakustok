<?php

namespace App\Services;

use App\Jobs\ProcessTransaction;
use App\Models\SupplierProduct;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransactionProcessor
{
    // 01/70 (timeout), 49 (duplikat) dan 50 (tidak ditemukan) bukan bukti aman untuk mengirim ulang ke seller lain.
    private const FAILED = ['02', '43', '51', '52', '53', '54', '55', '57', '58', '59', '62', '66', '68', '69', '71', '72', '73', '74', '84'];

    public function __construct(private WalletService $wallet, private SupplierDriver $driver, private WebhookService $webhooks) {}

    public function process(int $id, ?int $checkAttemptId = null): void
    {
        $attempt = DB::transaction(function () use ($id, $checkAttemptId) {
            $order = Transaction::lockForUpdate()->find($id);
            if (! $order || $order->status !== 'pending') {
                return null;
            }
            if ($this->recoverLocked($order)) {
                if ($checkAttemptId && ($confirmed = $this->confirmedPending($order)) && $confirmed->id === $checkAttemptId
                    && TradingMode::ordersEnabled() && TradingMode::guard() === $order->environment) {
                    $confirmed->touch();

                    return $confirmed;
                }

                return null;
            }
            if ($checkAttemptId) {
                return null;
            }
            if ($order->mode !== 'sandbox' && (! TradingMode::ordersEnabled() || TradingMode::guard() !== $order->environment)) {
                throw new H2hException('99', 'Mode transaksi berubah.', 503);
            }
            $last = $order->attempts()->latest('id')->first();
            if ($this->hasConflict($order) || ($last && $order->attempts()->where('id', '!=', $last->id)->where('result', '!=', 'failed')->exists())
                || $last?->result === 'success') {
                $order->update(['needs_review' => true]);

                return null;
            }
            if ($last && $last->result === 'pending') {
                if ($last->updated_at->gt(now()->subMinute())) {
                    return null;
                }
                $last->touch();

                return $last;
            }
            $seller = SupplierProduct::available()->where('product_id', $order->product_id)
                ->where('cost', '<=', $order->max_cost)->whereNotIn('id', $order->attempts()->select('supplier_product_id'))->first();
            if (! $seller) {
                $this->finish($order, 'failed');

                return null;
            }
            $order->update(['supplier_product_id' => $seller->id, 'cost' => $seller->cost]);
            $ref = 'S'.Str::ulid();

            return $order->attempts()->create([
                'supplier_product_id' => $seller->id, 'supplier_ref_id' => $ref, 'result' => 'pending',
                'request' => ['ref_id' => $ref, 'customer_no' => $order->destination.$order->zone,
                    'buyer_sku_code' => $seller->buyer_sku_code, 'max_price' => $seller->cost],
            ]);
        }, 3);
        if (! $attempt) {
            return;
        }
        // Jangan menahan lock saldo/transaksi selama menunggu jaringan.
        $driver = Transaction::findOrFail($id)->mode === 'sandbox' ? app(MockDriver::class) : $this->driver;
        $this->receive($attempt, $driver->transact($attempt->request));
    }

    public function callback(array $data): void
    {
        $attempt = TransactionAttempt::where('supplier_ref_id', $data['ref_id'])->first();
        if ($attempt && Transaction::whereKey($attempt->transaction_id)->where('mode', 'production')
            ->where('environment', TradingMode::guard())->exists()) {
            $this->receive($attempt, $data);
        }
    }

    private function receive(TransactionAttempt $attempt, array $raw): void
    {
        DB::transaction(function () use ($attempt, $raw) {
            $order = Transaction::lockForUpdate()->findOrFail($attempt->transaction_id);
            $attempt->refresh();
            $request = $attempt->request;
            $matches = ($raw['ref_id'] ?? null) === $request['ref_id']
                && ($raw['customer_no'] ?? null) === $request['customer_no']
                && ($raw['buyer_sku_code'] ?? null) === $request['buyer_sku_code'];
            $status = match (true) {
                ! $matches => 'pending',
                ($raw['status'] ?? null) === 'Sukses' && ($raw['rc'] ?? null) === '00' => 'success',
                ($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, self::FAILED, true) => 'failed',
                default => 'pending',
            };
            if ($attempt->result !== 'pending' || $order->status !== 'pending') {
                if ($attempt->result !== $status) {
                    $order->update(['needs_review' => true]);
                    DB::table('audit_logs')->insert([
                        'action' => 'transaction.conflict', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                        'after' => json_encode(['attempt' => $attempt->id, 'rejected' => $status]), 'created_at' => now(),
                    ]);
                }

                return;
            }
            $attempt->update(['raw_response' => $raw, 'result' => $status]);
            if ($status === 'failed') {
                if ($this->recoverLocked($order)) {
                    return;
                }
                if ($this->hasConflict($order) || $order->attempts()->where('result', '!=', 'failed')->exists()) {
                    $order->update(['needs_review' => true]);

                    return;
                }
                if (in_array($raw['rc'], ['51', '52', '54', '57', '59', '72', '73', '84'], true)) {
                    $this->finish($order, 'failed');
                } else {
                    ProcessTransaction::dispatch($order->id)->onQueue('transactions')->afterCommit();
                }
            } elseif ($status === 'success') {
                $sn = $raw['sn'] ?? null;
                $safe = is_string($sn) && preg_match('~\A[a-zA-Z0-9_/-]{1,128}\z~', $sn)
                    && ! preg_match('~digiflazz|whatsapp|telegram|seller|^0?8\d{8,12}$~i', $sn);
                if (is_int($raw['price'] ?? null) && $raw['price'] > 0) {
                    $order->cost = $raw['price'];
                }
                if (! $safe || $order->cost > $order->max_cost) {
                    $order->needs_review = true;
                }
                $this->finish($order, 'success', $safe ? $sn : null);
            }
        }, 3);
    }

    private function finish(Transaction $order, string $status, ?string $sn = null): void
    {
        $values = [
            'status' => $status, 'sn' => $sn, 'finalized_at' => now(), 'cost' => $order->cost,
            'needs_review' => $order->needs_review,
            'message' => $status === 'success' ? 'Transaksi berhasil.' : 'Transaksi gagal.',
        ];
        if (Transaction::whereKey($order->id)->where('status', 'pending')->update($values) !== 1) {
            return;
        }
        if ($status === 'failed' && $order->mode === 'production') {
            $this->wallet->refund($order);
        }
        $this->webhooks->schedule($order);
    }

    private function hasConflict(Transaction $order): bool
    {
        return DB::table('audit_logs')->where('subject_type', 'transaction')->where('subject_id', $order->id)
            ->where('action', 'transaction.conflict')->exists();
    }

    // Cek prabayar adalah topup ulang. Wajib ada bukti pemasok menerima referensi ini.
    public function confirmedPending(Transaction $order): ?TransactionAttempt
    {
        $attempt = $order->attempts()->latest('id')->first();
        if ($order->mode !== 'production' || $order->status !== 'pending' || $order->created_at->lte(now()->subDays(89))
            || $this->hasConflict($order) || $attempt?->result !== 'pending'
            || $order->attempts()->where('id', '!=', $attempt->id)->where('result', '!=', 'failed')->exists()
            || $attempt->updated_at->gt(now()->subMinute())) {
            return null;
        }
        $request = $attempt->request;
        $raw = $attempt->raw_response;

        return ($raw['status'] ?? null) === 'Pending' && ($raw['rc'] ?? null) === '03'
            && ($raw['ref_id'] ?? null) === $attempt->supplier_ref_id && $request['ref_id'] === $attempt->supplier_ref_id
            && ($raw['customer_no'] ?? null) === $request['customer_no'] && $request['customer_no'] === $order->destination.$order->zone
            && ($raw['buyer_sku_code'] ?? null) === $request['buyer_sku_code']
            && ($request['max_price'] ?? null) === $order->cost && $order->cost <= $order->max_cost
            ? $attempt : null;
    }

    // Pemanggil harus memegang kunci baris pesanan.
    public function recoverLocked(Transaction $order): bool
    {
        if ($order->status !== 'pending' || ! $order->created_at->lt(now()->subMinutes(15))) {
            return false;
        }

        $attempts = $order->attempts()->get();
        $safe = $attempts->isEmpty()
            ? $order->supplier_product_id === null
            : $attempts->every(function ($attempt) {
                $raw = $attempt->raw_response;

                return $attempt->result === 'failed' && ($raw['status'] ?? null) === 'Gagal'
                    && in_array($raw['rc'] ?? null, self::FAILED, true)
                    && ($raw['ref_id'] ?? null) === $attempt->supplier_ref_id
                    && ($attempt->request['ref_id'] ?? null) === $attempt->supplier_ref_id
                    && ($raw['customer_no'] ?? null) === ($attempt->request['customer_no'] ?? false)
                    && ($raw['buyer_sku_code'] ?? null) === ($attempt->request['buyer_sku_code'] ?? false);
            });
        if ($order->mode === 'production') {
            $entries = DB::table('balance_mutations')->where('reference_type', 'transaction')->where('reference_id', $order->id);
            $safe = $safe && $order->environment === TradingMode::guard() && $order->price > 0
                && ! (clone $entries)->where('type', 'refund')->exists()
                && $entries->where('user_id', $order->user_id)->where('type', 'purchase')->where('amount', -$order->price)->exists();
        }
        if (! $safe || $this->hasConflict($order)) {
            $order->update(['needs_review' => true]);

            return true;
        }

        $this->finish($order, 'failed');
        DB::table('audit_logs')->insert([
            'action' => 'transaction.expired', 'subject_type' => 'transaction', 'subject_id' => $order->id,
            'after' => json_encode(['attempts' => $attempts->count()]), 'created_at' => now(),
        ]);

        return true;
    }

    public function poll(): void
    {
        Transaction::where('status', 'pending')->where('created_at', '<', now()->subMinutes(15))
            ->eachById(function ($candidate) {
                DB::transaction(function () use ($candidate) {
                    $order = Transaction::lockForUpdate()->findOrFail($candidate->id);
                    $this->recoverLocked($order);
                }, 3);
            });
        Transaction::where('status', 'pending')->where('created_at', '>=', now()->subMinutes(15))
            ->where('created_at', '<=', now()->subMinute())->eachById(function ($order) {
                ProcessTransaction::dispatch($order->id)->onQueue('poller');
            });
    }
}
