<?php

namespace App\Services;

use App\Jobs\ProcessTransaction;
use App\Models\BalanceMutation;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdminTransactionService
{
    public function __construct(private WalletService $wallet) {}

    public function handle(User $actor, Transaction $order, string $action, string $reason): void
    {
        DB::transaction(function () use ($actor, $order, $action, $reason) {
            $order = Transaction::lockForUpdate()->findOrFail($order->id);
            $before = $order->only('status', 'needs_review');
            if ($action === 'refund') {
                // Perbaikan ledger lama saja. Status final dan transaksi yang masih ambigu tidak boleh diubah.
                $entries = BalanceMutation::where('reference_type', 'transaction')->where('reference_id', $order->id);
                if ($order->mode !== 'production' || $order->environment !== TradingMode::guard() || $order->status !== 'failed'
                    || $order->price < 1 || (clone $entries)->where('type', 'refund')->exists()
                    || ! $entries->where('user_id', $order->user_id)->where('type', 'purchase')->where('amount', -$order->price)->exists()) {
                    throw new H2hException('24', 'Refund hanya untuk pesanan gagal yang sudah didebit dan belum dikembalikan.', 409);
                }
                $this->wallet->refund($order);
            } elseif ($action === 'check' && app(TransactionProcessor::class)->recoverLocked($order)) {
                $order->refresh();
                if ($confirmed = app(TransactionProcessor::class)->confirmedPending($order)) {
                    ProcessTransaction::dispatch($order->id, $confirmed->id)->onQueue('poller')->afterCommit();
                }
            } elseif ($action === 'check') {
                $attempt = $order->attempts()->latest('id')->first();
                if ($order->status !== 'pending' || $attempt?->result !== 'pending' || $order->created_at->lt(now()->subMinutes(15))) {
                    throw new H2hException('22', 'Referensi tidak bisa dicek ulang otomatis. Cocokkan dengan laporan pemasok.');
                }
                ProcessTransaction::dispatch($order->id)->onQueue('poller')->afterCommit();
            } else {
                if ($action === 'resolve' && $order->status === 'pending') {
                    throw new H2hException('22', 'Jangan tutup tinjauan sebelum transaksi final.');
                }
                $order->update(['needs_review' => $action === 'flag']);
            }
            AdminAudit::record($actor, 'transaction.'.$action, 'transaction', $order->id, $before, [
                ...$order->only('status', 'needs_review'), 'reason' => $reason,
            ]);
        }, 3);
    }

    public function reviewDeposit(User $actor, Deposit $deposit, string $action, string $reason): void
    {
        DB::transaction(function () use ($actor, $deposit, $action, $reason) {
            $deposit = Deposit::lockForUpdate()->findOrFail($deposit->id);
            $before = $deposit->only('needs_review', 'status');
            if ($action === 'resolve' && $deposit->status === 'unpaid') {
                throw new H2hException('22', 'Tunggu status akhir tagihan sebelum menutup tinjauan.');
            }
            $deposit->update(['needs_review' => $action === 'flag']);
            AdminAudit::record($actor, 'deposit.'.$action, 'deposit', $deposit->id, $before, [
                'needs_review' => $deposit->needs_review, 'reason' => $reason,
            ]);
        });
    }
}
