<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class WebhookMonitor
{
    public const LABELS = ['ok' => 'Diterima', 'waiting' => 'Menunggu', 'attention' => 'Perlu diperiksa', 'closed' => 'Digantikan'];

    public function search(int $userId, array $filters): array
    {
        $rows = DB::table('webhook_deliveries as w')->join('transactions as t', 't.id', '=', 'w.transaction_id')
            ->where('t.user_id', $userId)
            ->select('w.id', 't.ref_id', 't.mode', 'w.attempt', 'w.http_status', 'w.outcome',
                'w.created_at', 'w.post_started_at', 'w.delivered_at', 'w.next_retry_at')
            ->selectRaw("CASE WHEN w.delivered_at IS NOT NULL OR w.http_status BETWEEN 200 AND 299 THEN 'ok'
                WHEN w.outcome = 'superseded' THEN 'closed'
                WHEN w.next_retry_at IS NOT NULL THEN 'waiting' ELSE 'attention' END AS result")
            ->selectRaw('CASE WHEN w.claim_token IS NULL THEN 0 ELSE 1 END AS claimed')
            ->when($filters['mode'] ?? null, fn ($q, $mode) => $q->where('t.mode', $mode))
            ->when($filters['hours'] ?? null, fn ($q, $hours) => $q->where('w.created_at', '>=', now()->subHours((int) $hours)));
        if (isset($filters['ref'])) {
            $rows->whereRaw("t.ref_id LIKE ? ESCAPE '!'", ['%'.str_replace('_', '!_', $filters['ref']).'%']);
        }

        $query = DB::query()->fromSub($rows, 'attempts');
        $counts = (clone $query)->selectRaw('result, count(*) as total')->groupBy('result')->pluck('total', 'result');
        $attempts = $query->when($filters['result'] ?? null, fn ($q, $result) => $q->where('result', $result))
            ->orderByDesc('id')->paginate(15)->appends(array_diff_key($filters, ['page' => true]));
        foreach ($attempts as $row) {
            $row->hint = match ($row->result) {
                'ok' => 'Penerimaan tercatat. Jangan kirim ulang.',
                'closed' => 'Pengiriman lain telah menggantikan pengiriman ini. Periksa riwayat referensi.',
                'waiting' => $row->claimed || $row->next_retry_at <= now()->toDateTimeString()
                    ? 'Sedang diproses. Jika tertahan, hubungi dukungan.' : 'Tunggu antrean atau majukan jadwal pengiriman.',
                default => match ($row->outcome) {
                    'blocked' => 'Alamat tujuan tidak publik. Periksa DNS dan IP server.',
                    'cancelled' => 'Konfigurasi berubah. Periksa kunci dan URL pada mode terkait.',
                    'unknown' => 'Penerimaan belum pasti. Cocokkan catatan penerima sebelum mengirim ulang.',
                    default => $row->http_status ? 'Respons di luar 2xx. Periksa log penerima dan balas 2xx setelah menyimpan event.' : 'Hasil belum tersedia. Cocokkan dengan penerima.',
                },
            };
        }

        return compact('counts', 'filters', 'attempts') + ['labels' => self::LABELS];
    }
}
