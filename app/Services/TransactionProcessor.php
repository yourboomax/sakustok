<?php

namespace App\Services;

use App\Jobs\ProcessTransaction;
use App\Models\SupplierProduct;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\DigiflazzSendLock;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SupplierDriver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransactionProcessor
{
    // 01/70 (timeout), 49 (duplikat) dan 50 (tidak ditemukan) bukan bukti aman untuk mengirim ulang ke seller lain.
    private const FAILED = ['02', '51', '52', '53', '54', '55', '57', '58', '59', '71', '72', '73', '74', '84'];

    // Digiflazz: transaksi tidak terbentuk. Penolakan cek tidak menjelaskan hasil POST sebelumnya.
    private const REJECTED = ['43', '62', '66', '68', '69'];

    public function __construct(private WalletService $wallet, private SupplierDriver $driver, private WebhookService $webhooks) {}

    public function process(int $id, ?int $checkAttemptId = null): void
    {
        $token = (string) Str::ulid();
        $attempt = DB::transaction(function () use ($id, $checkAttemptId, $token) {
            $order = Transaction::lockForUpdate()->find($id);
            if (! $order || $order->status !== 'pending' || $order->send_token !== null) {
                return null;
            }
            if ($order->environment === 'live' && $order->attempts()->exists() && ! $this->sameBuyer($order)) {
                $order->update(['needs_review' => true]);

                return null;
            }
            if (! $this->debitMatches($order)) {
                $order->update(['needs_review' => true]);

                return null;
            }
            $attempt = $this->selectLocked($order, $checkAttemptId);
            if ($attempt) {
                // Izin dan pemilihan upaya harus terlihat bersamaan oleh callback dan poller.
                $order->update(['send_token' => $token, 'buyer_hash' => $order->environment === 'live' ? $this->buyerHash() : null]);
            }

            return $attempt;
        }, 3);
        if (! $attempt) {
            return;
        }

        // Callback dapat menyimpan bukti selama HTTP, tetapi hanya pemegang izin boleh menyelesaikan pesanan.
        $raw = null;
        $expiredBeforeSend = false;
        $lock = null;
        try {
            $order = Transaction::findOrFail($id);
            if ($order->send_token === $token && $order->status === 'pending' && $attempt->refresh()->result === 'pending'
                && $this->sameBuyer($order) && $this->debitMatches($order) && ! $this->hasConflict($order)) {
                $driver = $order->mode === 'sandbox' ? app(MockDriver::class) : $this->driver;
                // Worker bisa terhenti sesudah komit pemilihan. Periksa lagi tepat sebelum I/O.
                $expiredBeforeSend = $checkAttemptId
                    ? $order->created_at->lte(now()->subDays(89))
                    : $order->created_at->lt(now()->subMinutes(15));
                if (! $expiredBeforeSend && $driver instanceof DigiflazzDriver) {
                    $lock = new DigiflazzSendLock;
                    $raw = $driver->sendGuarded($attempt->request, $id, $lock,
                        fn () => $this->canSend($order, $attempt, $token, $checkAttemptId));
                } elseif (! $expiredBeforeSend) {
                    $raw = $driver->transact($attempt->request);
                }
            }
        } finally {
            $this->receive($attempt, $raw, $token, $expiredBeforeSend, $lock);
        }
    }

    // Dipanggil di bawah kunci sesi yang juga wajib diambil callback sebelum menulis.
    private function canSend(Transaction $order, TransactionAttempt $attempt, string $token, ?int $checkAttemptId): bool
    {
        $order->refresh();
        $attempt->refresh();

        return $order->send_token === $token && $order->status === 'pending'
            && $attempt->result === 'pending' && $this->sameBuyer($order) && $this->debitMatches($order)
            && ! $this->hasConflict($order)
            && ($checkAttemptId ? $order->created_at->gt(now()->subDays(89))
                : $order->created_at->gte(now()->subMinutes(15)));
    }

    private function buyerHash(): string
    {
        return hash('sha256', (string) config('h2h.username'));
    }

    private function sameBuyer(Transaction $order): bool
    {
        return $order->environment !== 'live' || $order->buyer_hash === $this->buyerHash();
    }

    private function selectLocked(Transaction $order, ?int $checkAttemptId): ?TransactionAttempt
    {
        if ($this->recoverLocked($order)) {
            if ($checkAttemptId && ($confirmed = $this->confirmedPending($order)) && $confirmed->id === $checkAttemptId
                && TradingMode::ordersEnabled() && TradingMode::guard() === $order->environment) {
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
        $attempts = $order->attempts()->oldest('id')->get();
        $pending = $attempts->last()?->result === 'pending' ? $attempts->pop() : null;
        if ($this->hasConflict($order) || ! $this->allFailed($order, $attempts)
            || ($pending && (! $this->validRequest($order, $pending) || $pending->request['max_price'] !== $order->cost))) {
            $order->update(['needs_review' => true]);

            return null;
        }
        if ($pending) {
            if ($pending->updated_at->gt(now()->subMinute())) {
                return null;
            }

            return $pending;
        }
        $seller = SupplierProduct::available()->where('product_id', $order->product_id)
            ->where('supplier', $order->mode === 'sandbox' ? '=' : '!=', 'sandbox')
            ->where('cost', '<=', $order->max_cost)
            // FK menjadi NULL bila seller dihapus. NULL dalam NOT IN menolak semua cadangan.
            ->whereNotIn('id', $attempts->pluck('supplier_product_id')->filter())->first();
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
    }

    public function callback(array $data): void
    {
        $attempt = TransactionAttempt::where('supplier_ref_id', $data['ref_id'])->first();
        if ($attempt && Transaction::whereKey($attempt->transaction_id)->where('mode', 'production')
            ->where('environment', TradingMode::guard())->exists()) {
            $this->receive($attempt, $data);
        }
    }

    private function validRequest(Transaction $order, TransactionAttempt $attempt): bool
    {
        $request = $attempt->request;

        return ($request['ref_id'] ?? null) === $attempt->supplier_ref_id
            && ($request['customer_no'] ?? null) === $order->destination.$order->zone
            && is_string($request['buyer_sku_code'] ?? null) && $request['buyer_sku_code'] !== ''
            && is_int($request['max_price'] ?? null) && $request['max_price'] > 0 && $request['max_price'] <= $order->max_cost;
    }

    private function matches(Transaction $order, TransactionAttempt $attempt, array $raw): bool
    {
        return $this->validRequest($order, $attempt)
            && ($raw['ref_id'] ?? null) === $attempt->supplier_ref_id
            && ($raw['customer_no'] ?? null) === $attempt->request['customer_no']
            && ($raw['buyer_sku_code'] ?? null) === $attempt->request['buyer_sku_code'];
    }

    private function result(Transaction $order, TransactionAttempt $attempt, array $raw, bool $initialRejection = false): string
    {
        return match (true) {
            ! $this->matches($order, $attempt, $raw) => 'pending',
            ($raw['status'] ?? null) === 'Sukses' && ($raw['rc'] ?? null) === '00' => 'success',
            ($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, self::FAILED, true) => 'failed',
            $initialRejection && ($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, self::REJECTED, true) => 'failed',
            default => 'pending',
        };
    }

    private function acknowledged(Transaction $order, TransactionAttempt $attempt, array $raw): bool
    {
        return ($raw['status'] ?? null) === 'Pending' && ($raw['rc'] ?? null) === '03'
            && $this->matches($order, $attempt, $raw);
    }

    private function receive(
        TransactionAttempt $attempt,
        ?array $raw,
        ?string $token = null,
        bool $expiredBeforeSend = false,
        ?DigiflazzSendLock $lock = null,
    ): void {
        $apply = function () use ($attempt, $raw, $token, $expiredBeforeSend, $lock) {
            $order = Transaction::lockForUpdate()->findOrFail($attempt->transaction_id);
            $attempt->refresh();
            if ($token !== null) {
                if ($token !== $order->send_token) {
                    return;
                }
                if ($expiredBeforeSend && $attempt->result === 'pending') {
                    $order->update(['send_token' => null]);
                    // Hanya reservasi baru milik pengirim ini yang pasti belum pernah dikirim.
                    $unsent = $attempt->wasRecentlyCreated && $attempt->raw_response === null;
                    if ($unsent) {
                        $attempt->update(['result' => 'unsent']);
                    }
                    $this->recoverExpiredLocked($order, $unsent ? $attempt->id : null);

                    return;
                }
            }

            if ($raw !== null) {
                $initialRejection = $token !== null && $attempt->wasRecentlyCreated && $attempt->raw_response === null
                    && in_array($raw['rc'] ?? null, self::REJECTED, true);
                $status = $this->result($order, $attempt, $raw, $initialRejection);
                $ack = $this->acknowledged($order, $attempt, $raw);
                if ($attempt->result !== 'pending' || $order->status !== 'pending') {
                    // Respons nonfinal yang tertinggal tidak membatalkan bukti final.
                    $timeout = ($token !== null && $raw === ['error' => 'network'])
                        || (($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, ['01', '70'], true)
                            && $this->matches($order, $attempt, $raw));
                    // Penolakan sinkron cek ulang hanya menjelaskan POST cek, bukan transaksi asal.
                    $rejectedCheck = $token !== null && ! $attempt->wasRecentlyCreated
                        && ($raw['status'] ?? null) === 'Gagal' && in_array($raw['rc'] ?? null, self::REJECTED, true)
                        && $this->matches($order, $attempt, $raw);
                    if ($attempt->result !== $status && ! $ack && ! $timeout && ! $rejectedCheck) {
                        $order->update(['needs_review' => true]);
                        DB::table('audit_logs')->insert([
                            'action' => 'transaction.conflict', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                            'after' => json_encode(['attempt' => $attempt->id, 'rejected' => $status]), 'created_at' => now(),
                        ]);
                    }
                    if ($token === null) {
                        return;
                    }
                } elseif ($status === 'pending' && ! $ack && $this->acknowledged($order, $attempt, $attempt->raw_response ?? [])) {
                    $order->update(['needs_review' => true]);
                } else {
                    $timestamps = $attempt->timestamps;
                    try {
                        // Eloquent membuang pecahan detik. Jangan mundurkan batas kirim yang dibulatkan ke atas.
                        if ($token === null && $attempt->updated_at?->gt(now())) {
                            $attempt->timestamps = false;
                        }
                        $attempt->update([
                            'raw_response' => $raw, 'result' => $status,
                            'initial_rejection' => $initialRejection && $status === 'failed',
                        ]);
                    } finally {
                        // Laravel memakai ulang instance ini saat retry. Cast tanggal bergantung pada flag ini.
                        $attempt->timestamps = $timestamps;
                    }
                }
            }
            if ($token !== null) {
                // Jika sesi hilang selama HTTP tanpa bukti final, tahan token untuk rekonsiliasi.
                if ($lock?->needsReconciliation($attempt->result)) {
                    $order->update(['needs_review' => true]);
                } else {
                    $order->update(['send_token' => null]);
                }
            }
            if ($token !== null && $attempt->result === 'pending') {
                // Jeda dihitung dari akhir I/O, termasuk timeout yang mempertahankan bukti 03.
                $attempt->update(['updated_at' => now()->ceilSecond()]);
            }
            if ($order->send_token === null && $order->status === 'pending') {
                $this->settleLocked($order, $attempt);
            }
        };

        if ($token === null) {
            (new DigiflazzSendLock)->callback($attempt->transaction_id, $apply);
        } else {
            DB::transaction($apply, 3);
        }
    }

    private function settleLocked(Transaction $order, TransactionAttempt $attempt): void
    {
        $status = $attempt->result;
        $raw = $attempt->raw_response;
        if (! $this->debitMatches($order)) {
            $order->update(['needs_review' => true]);

            return;
        }
        if ($status === 'pending' || $this->hasConflict($order)) {
            return;
        }
        if ($status === 'failed') {
            if ($this->recoverLocked($order)) {
                return;
            }
            if (! $this->allFailed($order, $order->attempts()->get())) {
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
    }

    private function finish(Transaction $order, string $status, ?string $sn = null): void
    {
        $values = [
            'status' => $status, 'sn' => $sn, 'finalized_at' => now(), 'cost' => $order->cost,
            'needs_review' => $order->needs_review,
            'message' => $status === 'success' ? 'Transaksi berhasil.' : 'Transaksi gagal.',
        ];
        if (Transaction::whereKey($order->id)->where('status', 'pending')->whereNull('send_token')->update($values) !== 1) {
            return;
        }
        if ($status === 'failed' && $order->mode === 'production') {
            $this->wallet->refund($order);
        }
        $this->webhooks->schedule($order);
    }

    private function hasConflict(Transaction $order): bool
    {
        return DB::table('audit_logs')->useWritePdo()->where('subject_type', 'transaction')->where('subject_id', $order->id)
            ->where('action', 'transaction.conflict')->exists();
    }

    // Cek prabayar adalah topup ulang. Wajib ada bukti pemasok menerima referensi ini.
    public function confirmedPending(Transaction $order): ?TransactionAttempt
    {
        $attempts = $order->attempts()->oldest('id')->get();
        $attempt = $attempts->pop();
        if ($order->mode !== 'production' || $order->status !== 'pending' || $order->created_at->lte(now()->subDays(89))
            || $this->hasConflict($order) || $attempt?->result !== 'pending'
            || ! $this->allFailed($order, $attempts)
            || $attempt->updated_at->gt(now()->subMinute())) {
            return null;
        }

        return $this->sameBuyer($order) && $order->send_token === null
            && $this->acknowledged($order, $attempt, $attempt->raw_response ?? [])
            && $attempt->request['max_price'] === $order->cost ? $attempt : null;
    }

    private function storedResult(Transaction $order, TransactionAttempt $attempt): string
    {
        return $this->result($order, $attempt, $attempt->raw_response ?? [], (bool) $attempt->initial_rejection);
    }

    private function allFailed(Transaction $order, iterable $attempts): bool
    {
        foreach ($attempts as $attempt) {
            if ($attempt->result !== 'failed' || $this->storedResult($order, $attempt) !== 'failed') {
                return false;
            }
        }

        return true;
    }

    private function debitMatches(Transaction $order): bool
    {
        if ($order->mode === 'sandbox') {
            return true;
        }
        $entries = DB::table('balance_mutations')->where('reference_type', 'transaction')->where('reference_id', $order->id);

        return $order->environment === TradingMode::guard() && $order->price > 0
            && ! (clone $entries)->where('type', 'refund')->exists()
            && $entries->where('user_id', $order->user_id)->where('type', 'purchase')->where('amount', -$order->price)->exists();
    }

    // Hanya sesudah operator memastikan proses pemegang token sudah berhenti permanen.
    // Tunggu tenggat agar penyelesaian 02 tidak pernah memicu failover baru.
    public function settleStoppedSend(string $trxId, string $token): bool
    {
        return DB::transaction(function () use ($trxId, $token) {
            $order = Transaction::lockForUpdate()->where('trx_id', $trxId)->first();
            if (! $order || $order->status !== 'pending' || $order->send_token !== $token
                || ! $order->created_at->lt(now()->subMinutes(15)) || ! $this->sameBuyer($order)
                || $this->hasConflict($order) || ! $this->debitMatches($order)) {
                return false;
            }
            $attempts = $order->attempts()->oldest('id')->get();
            $attempt = $attempts->pop();
            if (! $attempt || ! $this->allFailed($order, $attempts) || $attempt->result === 'pending'
                || $attempt->result !== $this->storedResult($order, $attempt)) {
                return false;
            }

            $order->update(['send_token' => null, 'needs_review' => true]);
            $this->settleLocked($order, $attempt);
            DB::table('audit_logs')->insert([
                'action' => 'transaction.sender_stopped', 'subject_type' => 'transaction', 'subject_id' => $order->id,
                'after' => json_encode(['attempt' => $attempt->id, 'result' => $attempt->result]), 'created_at' => now(),
            ]);

            return true;
        }, 3);
    }

    // Pemanggil harus memegang kunci baris pesanan.
    public function recoverLocked(Transaction $order): bool
    {
        if ($order->status !== 'pending' || ! $order->created_at->lt(now()->subMinutes(15))) {
            return false;
        }

        if ($order->send_token !== null) {
            $order->update(['needs_review' => true]);

            return true;
        }

        return $this->recoverExpiredLocked($order);
    }

    private function recoverExpiredLocked(Transaction $order, ?int $unsentId = null): bool
    {
        $attempts = $order->attempts()->get();
        $safe = $attempts->isEmpty()
            ? $order->supplier_product_id === null
            : $this->allFailed($order, $attempts->reject(fn ($attempt) => $attempt->id === $unsentId));
        if (! $safe || ! $this->debitMatches($order) || $this->hasConflict($order)) {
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
