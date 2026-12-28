<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\MemberTransfer;
use App\Services\Deposits\BinancePay;
use App\Services\Deposits\BinanceReview;
use Illuminate\Support\Facades\DB;

final class LedgerInspection
{
    /** Satu snapshot untuk mutasi, sumber dana, audit koreksi dan saldo. Tidak pernah memuat kredensial. */
    public function counts(): array
    {
        $after = DB::connection()->getQueryGrammar()->wrap('a.after');
        $sql = <<<SQL
            WITH journal AS (
                SELECT user_id, balance_after,
                    SUM(amount) OVER (PARTITION BY user_id ORDER BY id ROWS UNBOUNDED PRECEDING) AS running_total
                FROM balance_mutations
            ), totals AS (
                SELECT user_id, SUM(amount) AS total FROM balance_mutations GROUP BY user_id
            ), accounts AS (
                SELECT user_id FROM balances UNION SELECT user_id FROM totals
            ), entries AS (
                SELECT 'deposit' AS source_type, id AS source_id, 'deposit' AS kind, user_id, amount, 1 AS expected
                FROM deposits WHERE status = 'paid'
                UNION ALL
                SELECT 'transaction', id, 'purchase', user_id, -price, 1 FROM transactions WHERE mode = 'production'
                UNION ALL
                SELECT 'transaction', id, 'refund', user_id, price, 1 FROM transactions
                    WHERE mode = 'production' AND status = 'failed'
                UNION ALL
                SELECT 'transaction', id, 'partial_refund', user_id, refunded_amount, 1 FROM transactions
                    WHERE mode = 'production' AND status = 'success' AND refunded_amount <> 0
                UNION ALL
                SELECT 'member_transfer', id, CASE WHEN kind = 'voucher' THEN 'voucher_hold' ELSE 'transfer_out' END,
                    sender_id, -amount, 1 FROM member_transfers
                UNION ALL
                SELECT 'member_transfer', id, CASE WHEN kind = 'voucher' THEN 'voucher_in' ELSE 'transfer_in' END,
                    recipient_id, amount, 1 FROM member_transfers WHERE status = 'paid'
                UNION ALL
                SELECT 'member_transfer', id, 'voucher_return', sender_id, amount, 1 FROM member_transfers
                    WHERE kind = 'voucher' AND status IN ('expired', 'cancelled')
                UNION ALL
                SELECT reference_type, reference_id, type, user_id, amount, 0 FROM balance_mutations
                    WHERE type <> 'adjustment' OR reference_type <> 'audit'
            ), mismatched AS (
                SELECT source_type, source_id, kind FROM entries
                GROUP BY source_type, source_id, kind
                HAVING COUNT(*) <> 2 OR SUM(expected) <> 1 OR MIN(user_id) <> MAX(user_id)
                    OR MIN(amount) <> MAX(amount)
                    OR (kind IN ('purchase', 'transfer_out', 'voucher_hold') AND MAX(amount) >= 0)
                    OR (kind NOT IN ('purchase', 'transfer_out', 'voucher_hold') AND MIN(amount) <= 0)
            ), invalid_transfers AS (
                SELECT id FROM member_transfers
                WHERE sender_id = recipient_id OR amount <= 0 OR kind NOT IN ('transfer', 'voucher')
                    OR (kind = 'transfer' AND (status <> 'paid' OR code_hash IS NOT NULL OR expires_at IS NOT NULL))
                    OR (kind = 'voucher' AND (status NOT IN ('held', 'paid', 'expired', 'cancelled')
                        OR expires_at IS NULL OR code_hash IS NULL))
                    OR (status = 'held' AND completed_at IS NOT NULL)
                    OR (status <> 'held' AND completed_at IS NULL)
            )
            SELECT 'koreksi' AS label, 0 AS issues, m.amount, m.note, $after AS evidence
            FROM audit_logs a
            LEFT JOIN balance_mutations m ON m.type = 'adjustment' AND m.reference_type = 'audit'
                AND m.reference_id = a.id AND m.user_id = a.subject_id
            WHERE a.action = 'balance.adjusted'
            UNION ALL
            SELECT 'tanpa_audit', COUNT(*), NULL, NULL, NULL FROM balance_mutations m
            WHERE m.type = 'adjustment' AND m.reference_type = 'audit' AND NOT EXISTS (
                SELECT 1 FROM audit_logs a WHERE a.id = m.reference_id AND a.action = 'balance.adjusted'
                    AND a.subject_type = 'user' AND a.actor_id IS NOT NULL
            )
            UNION ALL
            SELECT 'saldo_berjalan', COUNT(*), NULL, NULL, NULL FROM journal
            WHERE balance_after IS NULL OR balance_after <> running_total OR running_total < 0
            UNION ALL
            SELECT 'saldo_cache', COUNT(*), NULL, NULL, NULL FROM accounts a
            LEFT JOIN totals t ON a.user_id = t.user_id LEFT JOIN balances b ON a.user_id = b.user_id
            WHERE COALESCE(t.total, 0) <> COALESCE(b.amount, 0)
            UNION ALL
            SELECT 'referensi', (SELECT COUNT(*) FROM mismatched) + (SELECT COUNT(*) FROM invalid_transfers), NULL, NULL, NULL
            SQL;

        $counts = ['saldo_berjalan' => 0, 'saldo_cache' => 0, 'referensi' => 0, 'koreksi' => 0];
        foreach (DB::cursor($sql) as $row) {
            if ($row->label === 'tanpa_audit') {
                $counts['koreksi'] += (int) $row->issues;
            } elseif ($row->label === 'koreksi') {
                // Bandingkan JSON di PHP tanpa konversi uang ke desimal atau fungsi JSON khusus vendor.
                $audit = json_decode($row->evidence, true, flags: JSON_THROW_ON_ERROR);
                if (! is_int($audit['amount'] ?? null) || ! $audit['amount'] || $audit['amount'] !== (int) $row->amount
                    || blank($row->note) || ($audit['reason'] ?? null) !== $row->note) {
                    $counts['koreksi']++;
                }
            } else {
                $counts[$row->label] = (int) $row->issues;
            }
        }

        // Termasuk penerima voucher tertahan yang belum punya baris kredit di jurnal.
        // Bukti ini hanya mengikat kolom asal yang tidak berubah selama penyelesaian.
        foreach (MemberTransfer::query()->lazyById(500) as $transfer) {
            if (! $transfer->isIntact()) {
                $counts['referensi']++;
            }
        }

        Deposit::where(fn ($query) => $query->where('method', BinancePay::METHOD)
            ->orWhereNotNull('manual_proof_hash')->orWhereNotNull('manual_submitted_at')
            ->orWhereNotNull('manual_approval_id')->orWhereNotNull('manual_receipt_hash'))
            ->chunkById(500, function ($bills) use (&$counts) {
                $ids = $bills->pluck('manual_approval_id')->filter()->all();
                $grants = ApprovalGrant::executedPayloads($ids, BinanceReview::ACTION);
                foreach ($bills as $bill) {
                    if (! BinanceReview::intact($bill, $grants)) {
                        $counts['referensi']++;
                    }
                }
            });

        return $counts;
    }
}
