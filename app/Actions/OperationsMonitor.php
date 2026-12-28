<?php

namespace App\Actions;

use App\Services\AdminReconciliationService;
use App\Services\FraudLogScope;
use App\Services\FraudMonitor;
use App\Services\ServiceReadiness;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class OperationsMonitor
{
    public const SOURCES = [
        'security' => 'Login dan keamanan', 'api' => 'Permintaan API', 'callbacks' => 'Callback masuk',
        'webhooks' => 'Webhook keluar', 'orders' => 'Transaksi', 'attempts' => 'Pengiriman ke pemasok',
        'deposits' => 'Deposit', 'wallet' => 'Mutasi saldo', 'catalog' => 'Sinkronisasi katalog',
        'audit' => 'Tindakan admin', 'jobs' => 'Job gagal',
        'prices' => 'Harga dan status', 'sellers' => 'Urutan seller', 'transfers' => 'Transfer dan voucher',
        'reconciliations' => 'Rekonsiliasi harian', 'approvals' => 'Persetujuan', 'fraud' => 'Kasus anti-fraud',
        'tickets' => 'Tiket bantuan', 'notices' => 'Notifikasi admin', 'partner' => 'Notifikasi pemasok',
    ];

    /** Pengelompokan di halaman log. Setiap sumber di atas muncul tepat sekali. */
    public const GROUPS = [
        'Transaksi' => ['orders', 'attempts', 'api', 'webhooks', 'callbacks', 'partner'],
        'Uang' => ['deposits', 'wallet', 'transfers', 'reconciliations'],
        'Produk' => ['prices', 'catalog', 'sellers'],
        'Admin dan keamanan' => ['audit', 'approvals', 'security', 'fraud'],
        'Sistem' => ['jobs', 'notices', 'tickets'],
    ];

    /** Sumber yang punya arti "bermasalah", untuk saringan Hanya galat. */
    public const FAILURES = ['api', 'webhooks', 'orders', 'attempts', 'deposits', 'catalog'];

    public const STATES = ['open' => 'Baru', 'investigating' => 'Sedang diperiksa', 'resolved' => 'Selesai', 'dismissed' => 'Bukan fraud'];

    public function summary(): array
    {
        $since = now()->subDay();
        $open = DB::table('fraud_alerts')->whereIn('state', ['open', 'investigating']);
        $api = DB::table('api_logs')->where('created_at', '>=', $since);
        $webhooks = DB::table('webhook_deliveries')->where('updated_at', '>=', $since);
        $last = ServiceReadiness::lastScan();
        $orders = DB::table('transactions')->where('environment', TradingMode::current())->where('mode', 'production');

        return [
            'readiness' => app(ServiceReadiness::class)->report(),
            'attention' => $this->attention(),
            'lastScan' => $last, 'overdue' => ! $last || $last->lt(now()->subMinutes(ServiceReadiness::SCAN_MINUTES)),
            'alerts' => (clone $open)->count(), 'critical' => (clone $open)->where('level', 'critical')->count(),
            'recent' => $open->orderBy('level')->orderByDesc('last_seen_at')->limit(8)->get(),
            'apiCount' => (clone $api)->count(), 'apiErrors' => $api->where('status_code', '>=', 400)->count(),
            'webhookErrors' => $webhooks->whereNull('delivered_at')->whereNull('next_retry_at')->count(),
            'lateWebhooks' => DB::table('webhook_deliveries')->where('next_retry_at', '<', now()->subMinute())->count(),
            'failedJobs' => DB::table('failed_jobs')->where('failed_at', '>=', $since)->count(),
            'queues' => DB::table('jobs')->groupBy('queue')->orderBy('queue')
                ->selectRaw('queue, COUNT(*) AS total, MIN(available_at) AS first_due, SUM(CASE WHEN available_at <= ? AND reserved_at IS NULL THEN 1 ELSE 0 END) AS ready', [now()->timestamp])->get(),
            'deposits' => DB::table('deposits')->where('environment', TradingMode::current())->where('needs_review', true)->count(),
            'stale' => SupplierRegistry::overdue(clone $orders)->count(), 'awaiting' => SupplierRegistry::awaiting($orders)->count(),
        ];
    }

    private function attention(): array
    {
        $cases = [];
        $mode = TradingMode::current();
        foreach (DB::table('deposits')->where('environment', $mode)
            ->where(fn ($query) => $query->where('needs_review', true)->orWhere('status', 'unpaid'))
            ->orderByDesc('needs_review')->orderBy('expired_at')->limit(10)->get(['id', 'needs_review', 'expired_at']) as $row) {
            $cases[] = ['Deposit', $row->id, $row->needs_review ? 'Tinjau pembayaran dan mutasi sebelum menindaklanjuti.'
                : (Carbon::parse($row->expired_at)->isPast() ? 'Lewat tenggat. Periksa jadwal kedaluwarsa.' : 'Belum dibayar. Tunggu konfirmasi otomatis.')];
        }
        foreach (DB::table('transactions')->where('environment', $mode)->where('mode', 'production')
            ->where(fn ($q) => $q->where('needs_review', true)->orWhere(fn ($q) => SupplierRegistry::overdue($q)))
            ->oldest()->limit(10)->pluck('id') as $id) {
            $cases[] = ['Pembelian', $id, 'Periksa riwayat dan status akhir dengan referensi yang sama.'];
        }
        foreach (app(AdminReconciliationService::class)->discrepancies()->select('u.id')->orderBy('u.id')->limit(10)->get() as $row) {
            $cases[] = ['Akun', $row->id, 'Selisih saldo dan mutasi. Telusuri kredit, debit dan refund di Rekonsiliasi.'];
        }

        return $cases;
    }

    public function alerts(array $filters): array
    {
        $query = DB::table('fraud_alerts as a')->leftJoin('users as u', 'a.reviewer_id', '=', 'u.id')
            ->select('a.*', 'u.name as reviewer');
        foreach (['level', 'rule', 'state', 'ip', 'user_id'] as $filter) {
            if (filled($filters[$filter] ?? null)) {
                $query->where('a.'.$filter, $filters[$filter]);
            }
        }
        if (isset($filters['case'])) {
            $query->where('a.id', $filters['case']);
        }
        $cases = $query->orderByRaw("CASE WHEN a.state IN ('open','investigating') THEN 0 ELSE 1 END")
            ->orderBy('a.level')->orderByDesc('a.last_seen_at')->orderByDesc('a.id')->paginate(15)->withQueryString();

        return ['cases' => $cases, 'states' => self::STATES, 'rules' => FraudMonitor::RULES];
    }

    public function alert(int $id): array
    {
        $scope = new FraudLogScope($id);
        abort_unless(isset(self::STATES[$scope->alert->state]), 404);

        return [
            'scope' => $scope, 'sources' => self::SOURCES,
            'rule' => FraudMonitor::RULES[$scope->alert->rule], 'state' => self::STATES[$scope->alert->state],
        ];
    }

    public function logs(array $filters): array
    {
        $source = $filters['source'] ?? 'security';
        $scope = isset($filters['case']) ? new FraudLogScope((int) $filters['case']) : null;
        $fixed = $scope?->filters($source) ?? [];
        abort_if(isset($filters['subject_id']) && (int) $filters['subject_id'] !== ($fixed['subject_id'] ?? null), 404);
        $filters = $fixed + $filters;
        [$table, $fields, $time, $user, $ip] = self::definition($source);
        // Lonjakan dan tujuan bersama dihitung saat pesanan dibuat, meski statusnya berubah kemudian.
        if ($source === 'orders' && $scope?->start) {
            $time = 'created_at';
        }
        $query = self::rows($source)->select([...$fields, $time.' as occurred_at']);
        $scope?->constrain($query, $source);
        if (! empty($filters['recent'])) {
            $query->where($time, '>=', now()->subDay());
        }
        if (! empty($filters['errors'])) {
            self::failures($query, $source);
        }
        if (isset($filters['from']) && ! isset($fixed['from'])) {
            $query->where($time, '>=', Carbon::parse($filters['from'], 'Asia/Jakarta')->startOfDay()->utc());
        }
        if (isset($filters['until']) && ! isset($fixed['until'])) {
            $query->where($time, '<', Carbon::parse($filters['until'], 'Asia/Jakarta')->startOfDay()->addDay()->utc());
        }
        if ($user && isset($filters['user_id'])) {
            $query->where($user, $filters['user_id']);
        }
        if ($ip && isset($filters['ip'])) {
            $query->where($ip, $filters['ip']);
        }
        if (isset($filters['id'])) {
            $query->where('id', $filters['id']);
        }
        $http = in_array('http_status', $fields, true) ? 'http_status' : ($source === 'api' ? 'status_code' : null);
        if ($http && isset($filters['http'])) {
            $query->where($http, $filters['http']);
        }
        $logs = $query->orderByDesc($time)->orderByDesc('id')->paginate(30)->appends($filters);

        return ['sources' => self::SOURCES, 'activity' => self::activity(), ...compact('source', 'logs', 'user', 'ip', 'http', 'scope', 'fixed', 'filters')];
    }

    /**
     * Kolom yang dipilih dibatasi di server. Jangan memuat payload, stack trace, data tujuan, isi tiket, atau URL webhook.
     *
     * @return array{string, list<string>, string, ?string, ?string} tabel, kolom, waktu, kolom akun, kolom IP
     */
    private static function definition(string $source): array
    {
        return match ($source) {
            'security', 'callbacks' => ['security_events', ['id', 'user_id', 'event', 'ip', 'http_status'], 'created_at', 'user_id', 'ip'],
            'api' => ['api_logs', ['id', 'user_id', 'method', 'path', 'ip', 'status_code', 'duration_ms'], 'created_at', 'user_id', 'ip'],
            'webhooks' => ['webhook_deliveries', ['id', 'transaction_id', 'attempt', 'http_status', 'delivered_at', 'next_retry_at'], 'updated_at', null, null],
            'orders' => ['transactions', ['id', 'user_id', 'trx_id', 'sku', 'price', 'status', 'mode', 'channel'], 'updated_at', 'user_id', null],
            'attempts' => ['transaction_attempts', ['id', 'transaction_id', 'result', 'supplier_product_id'], 'updated_at', null, null],
            'deposits' => ['deposits', ['id', 'user_id', 'merchant_ref', 'method', 'amount', 'status', 'needs_review'], 'updated_at', 'user_id', null],
            'wallet' => ['balance_mutations', ['id', 'user_id', 'type', 'amount', 'balance_after', 'reference_type', 'reference_id'], 'created_at', 'user_id', null],
            'catalog' => ['catalog_syncs', ['id', 'actor_id', 'source', 'environment', 'status', 'received', 'repriced'], 'updated_at', 'actor_id', null],
            'audit' => ['audit_logs', ['id', 'actor_id', 'action', 'subject_type', 'subject_id', 'ip'], 'created_at', 'actor_id', 'ip'],
            'jobs' => ['failed_jobs', ['id', 'queue', 'connection'], 'failed_at', null, null],
            'prices' => ['catalog_changes', ['id', 'product_id', 'previous_price', 'price', 'previous_special_price', 'special_price', 'previous_status', 'status'], 'created_at', null, null],
            'sellers' => ['seller_order_logs', ['id', 'product_id', 'supplier_product_id', 'actor_id'], 'created_at', 'actor_id', null],
            'transfers' => ['member_transfers', ['id', 'sender_id', 'recipient_id', 'kind', 'amount', 'status'], 'updated_at', 'sender_id', null],
            'reconciliations' => ['reconciliations', ['id', 'day', 'expected', 'reported', 'wallet_mismatches', 'unresolved'], 'updated_at', null, null],
            'approvals' => ['approval_requests', ['id', 'action_type', 'target_type', 'target_id', 'status', 'maker_id', 'approver_id'], 'updated_at', 'maker_id', null],
            'fraud' => ['fraud_alerts', ['id', 'rule', 'level', 'state', 'user_id', 'ip', 'reviewer_id'], 'last_seen_at', 'user_id', 'ip'],
            'tickets' => ['member_tickets', ['id', 'user_id', 'topic', 'status'], 'updated_at', 'user_id', null],
            'notices' => ['admin_notifications', ['id', 'kind', 'target_id', 'amount'], 'created_at', null, null],
            'partner' => ['partner_notifications', ['id', 'event', 'attempts', 'processed_at'], 'received_at', null, null],
        };
    }

    private static function rows(string $source): Builder
    {
        $query = DB::table(self::definition($source)[0]);
        if ($source === 'callbacks') {
            $query->whereIn('event', ['callback.tripay', 'callback.digiflazz']);
        } elseif ($source === 'security') {
            $query->whereNotIn('event', ['callback.tripay', 'callback.digiflazz']);
        }

        return $query;
    }

    private static function failures(Builder $query, string $source): void
    {
        match ($source) {
            'api' => $query->where('status_code', '>=', 400),
            'webhooks' => $query->whereNull('delivered_at')->whereNull('next_retry_at'),
            'orders', 'catalog' => $query->where('status', 'failed'),
            'attempts' => $query->where('result', 'failed'),
            'deposits' => $query->where('needs_review', true),
            default => null,
        };
    }

    /** @return array<string, int> jumlah catatan 24 jam terakhir per sumber, disimpan sebentar karena membaca banyak tabel */
    public static function activity(): array
    {
        return cache()->remember('monitor.activity', 60, fn () => collect(self::SOURCES)->map(
            fn ($label, $source) => self::rows($source)->where(self::definition($source)[2], '>=', now()->subDay())->count(),
        )->all());
    }
}
