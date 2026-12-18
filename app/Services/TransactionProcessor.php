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

    public function process(int $id): void
    {
        $attempt = DB::transaction(function () use ($id) {
            $order = Transaction::lockForUpdate()->find($id);
            if (! $order || $order->status !== 'pending') {
                return null;
            }
            if ($order->created_at->lt(now()->subMinutes(15))) {
                $order->update(['needs_review' => true]);

                return null;
            }
            if ($order->mode !== 'sandbox' && (! TradingMode::ordersEnabled() || TradingMode::guard() !== $order->environment)) {
                throw new H2hException('99', 'Mode transaksi berubah.', 503);
            }
            $last = $order->attempts()->latest('id')->first();
            if ($last && $last->result === 'pending') {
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

    public function poll(): void
    {
        Transaction::where('status', 'pending')->where('created_at', '<', now()->subMinutes(15))
            ->where('needs_review', false)->update(['needs_review' => true]);
        Transaction::where('status', 'pending')->where('created_at', '>=', now()->subMinutes(15))
            ->where('created_at', '<=', now()->subMinute())->eachById(function ($order) {
                ProcessTransaction::dispatch($order->id)->onQueue('poller');
            });
    }
}
