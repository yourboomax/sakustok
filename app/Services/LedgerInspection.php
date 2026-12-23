<?php

namespace App\Services;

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
                SELECT reference_type, reference_id, type, user_id, amount, 0 FROM balance_mutations
                    WHERE type <> 'adjustment' OR reference_type <> 'audit'
            ), mismatched AS (
                SELECT source_type, source_id, kind FROM entries
                GROUP BY source_type, source_id, kind
                HAVING COUNT(*) <> 2 OR SUM(expected) <> 1 OR MIN(user_id) <> MAX(user_id)
                    OR MIN(amount) <> MAX(amount)
                    OR (kind = 'purchase' AND MAX(amount) >= 0)
                    OR (kind <> 'purchase' AND MIN(amount) <= 0)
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
            SELECT 'referensi', COUNT(*), NULL, NULL, NULL FROM mismatched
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

        return $counts;
    }
}
