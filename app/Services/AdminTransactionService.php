<?php

namespace App\Services;

use App\Jobs\ProcessTransaction;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdminTransactionService
{
    /**
     * Tindakan satu admin: tandai tinjauan, cek ulang bukti, atau tutup tinjauan berbukti lengkap.
     * Refund manual, bukti alternatif, pelepasan SN dan penutupan tinjauan tanpa bukti lengkap
     * hanya lewat ApprovalService (dua admin). request_id mencegah klik ganda menulis dua kali.
     */
    public function handle(User $actor, Transaction $order, string $action, string $reason, string $requestId): void
    {
        if (! in_array($action, ['flag', 'resolve', 'check'], true)) {
            throw new H2hException('22', 'Refund dan koreksi hanya lewat persetujuan dua admin.');
        }
        DB::transaction(function () use ($actor, $order, $action, $reason, $requestId) {
            // Sesi dapat memuat status admin lama. Kunci akun pelaksana (bersama) sebelum pesanan dan
            // saldo. Pembekuan admin yang sedang berjalan menahan tindakan ini sampai komit, lalu ditolak.
            $actor = ActiveAccount::lock($actor->id);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Tindakan ini memerlukan admin aktif.', 403);
            }
            $order = Transaction::lockForUpdate()->findOrFail($order->id);
            if (DB::table('audit_logs')->where('request_id', $requestId)->exists()) {
                throw new H2hException('24', 'Tindakan sudah diproses. Muat ulang halaman.', 409);
            }
            $processor = app(TransactionProcessor::class);
            $before = $order->only('status', 'needs_review');
            if ($action === 'check' && $processor->recoverLocked($order)) {
                $order->refresh();
                if ($confirmed = $processor->confirmedPending($order)) {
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
                if ($action === 'resolve' && ! $processor->reviewComplete($order)) {
                    throw new H2hException('22', 'Bukti belum lengkap (SN, harga, konflik atau refund). Tutup lewat persetujuan dua admin.');
                }
                $order->update(['needs_review' => $action === 'flag']);
            }
            AdminAudit::record($actor, 'transaction.'.$action, 'transaction', $order->id, $before, [
                ...$order->only('status', 'needs_review'), 'reason' => $reason,
            ], $requestId);
        }, 3);
    }

    /**
     * Satu admin hanya boleh menandai deposit untuk ditinjau. Penutupan tinjauan lewat persetujuan
     * dua admin (deposit.resolve di ApprovalService).
     */
    public function flagDeposit(User $actor, Deposit $deposit, string $reason, string $requestId): void
    {
        DB::transaction(function () use ($actor, $deposit, $reason, $requestId) {
            $actor = ActiveAccount::lock($actor->id);
            if (! $actor->isAdmin()) {
                throw new H2hException('13', 'Tindakan ini memerlukan admin aktif.', 403);
            }
            $deposit = Deposit::lockForUpdate()->findOrFail($deposit->id);
            if (DB::table('audit_logs')->where('request_id', $requestId)->exists()) {
                throw new H2hException('24', 'Tindakan sudah diproses. Muat ulang halaman.', 409);
            }
            $before = $deposit->only('needs_review', 'status');
            $deposit->update(['needs_review' => true]);
            AdminAudit::record($actor, 'deposit.flag', 'deposit', $deposit->id, $before, [
                'needs_review' => true, 'reason' => $reason,
            ], $requestId);
        }, 3);
    }
}
