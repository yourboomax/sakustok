<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Skor seller dari riwayat upaya transaksi nyata (production/live), bukan dari data uji.
 *
 * Skor 0-1000 = 70% tingkat sukses + 30% kecepatan. Seller dengan sampel sedikit
 * diberi skor menengah agar tidak naik/turun karena 1-2 upaya saja. Skor hanya
 * informasi untuk admin: urutan seller tidak pernah diubah otomatis.
 */
class SellerScoring
{
    private const MIN_SAMPLE = 5;

    public function scoreAll(): int
    {
        $duration = match (DB::connection()->getDriverName()) {
            'sqlite' => '(julianday(t.finalized_at) - julianday(a.created_at)) * 86400',
            'pgsql' => 'EXTRACT(EPOCH FROM (t.finalized_at - a.created_at))',
            default => 'TIMESTAMPDIFF(SECOND, a.created_at, t.finalized_at)',
        };

        $rows = DB::table('transaction_attempts as a')
            ->join('transactions as t', 't.id', '=', 'a.transaction_id')
            ->join('supplier_products as s', 's.id', '=', 'a.supplier_product_id')
            ->join('products as p', 'p.id', '=', 's.product_id')
            ->whereColumn('p.id', 't.product_id')->whereColumn('p.sku', 't.sku')
            ->whereColumn('p.environment', 't.environment')->where('s.supplier', '!=', 'sandbox')
            ->where('t.mode', 'production')->where('t.environment', 'live')
            ->where('a.created_at', '<=', now())
            ->whereIn('a.result', ['success', 'failed'])
            ->groupBy('a.supplier_product_id')
            ->select([
                'a.supplier_product_id',
                DB::raw('COUNT(*) AS attempts'),
                DB::raw("SUM(CASE WHEN a.result = 'success' THEN 1 ELSE 0 END) AS successes"),
                DB::raw("SUM(CASE WHEN a.result = 'failed' THEN 1 ELSE 0 END) AS failures"),
            ])
            ->selectRaw("AVG(CASE WHEN a.result = 'success' AND t.finalized_at >= a.created_at
                AND t.finalized_at <= ? THEN $duration END) AS avg_seconds", [now()])->get();

        foreach ($rows as $row) {
            $attempts = (int) $row->attempts;
            $rate = $attempts > 0 ? (int) $row->successes / $attempts : 0.0;
            // Kecepatan: 0 detik = penuh, 120 detik atau lebih = nol.
            $speed = $row->avg_seconds === null ? 0.5 : max(0.0, min(1.0, 1 - ((float) $row->avg_seconds / 120)));
            $confidence = min(1.0, $attempts / self::MIN_SAMPLE);
            $raw = (0.7 * $rate) + (0.3 * $speed);
            $score = (int) round((500 * (1 - $confidence)) + (1000 * $raw * $confidence));

            DB::table('seller_scores')->upsert([[
                'supplier_product_id' => $row->supplier_product_id,
                'attempts' => $attempts, 'successes' => (int) $row->successes, 'failures' => (int) $row->failures,
                'avg_final_seconds' => $row->avg_seconds === null ? null : (int) round($row->avg_seconds),
                'score' => $score, 'scored_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]], ['supplier_product_id'], ['attempts', 'successes', 'failures', 'avg_final_seconds', 'score', 'scored_at', 'updated_at']);
        }

        return $rows->count();
    }
}
