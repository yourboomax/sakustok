<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Services\Suppliers\AttemptEvidence;
use App\Services\Suppliers\SupplierEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class FinancialReport
{
    public const PRESETS = [
        'today' => 'Hari ini', 'yesterday' => 'Kemarin', 'week' => '7 hari terakhir', 'month30' => '30 hari terakhir',
        'month' => 'Bulan ini', 'previous' => 'Bulan lalu', 'custom' => 'Rentang khusus',
    ];

    public const REASONS = [
        'estimated' => 'Harga pemasok belum terverifikasi',
        'transcription' => 'Bukti alternatif dari operator',
        'unknown' => 'Bukti biaya tidak lengkap atau tidak sah',
        'disputed' => 'Konflik bukti atau selisih biaya belum terselesaikan',
        'held' => 'Biaya di atas batas, menunggu rekonsiliasi',
    ];

    private const PAGE_SIZE = 25;

    /** Paginasi memakai offset. Halaman lebih dalam dicapai dengan mempersempit rentang tanggal. */
    public const MAX_PAGE = 200;

    public readonly CarbonImmutable $start;

    public readonly CarbonImmutable $until;

    public readonly string $period;

    public function __construct(array $filters = [])
    {
        $filters['period'] ??= isset($filters['from']) || isset($filters['until']) ? 'custom' : 'today';
        $input = Validator::make($filters, [
            'period' => ['required', 'string', Rule::in(array_keys(self::PRESETS))],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'until' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
        ])->validate();
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $this->period = $input['period'];
        [$start, $until] = match ($this->period) {
            'today' => [$today, $today],
            'yesterday' => [$today->subDay(), $today->subDay()],
            'week' => [$today->subDays(6), $today],
            'month30' => [$today->subDays(29), $today],
            'month' => [$today->startOfMonth(), $today],
            'previous' => [$today->startOfMonth()->subMonth(), $today->startOfMonth()->subDay()],
            'custom' => [CarbonImmutable::parse($input['from'], 'Asia/Jakarta'), CarbonImmutable::parse($input['until'], 'Asia/Jakarta')],
        };
        if ($until < $start || $until > $start->addDays(30)) {
            throw ValidationException::withMessages(['until' => 'Pilih rentang berurutan maksimal 31 hari WIB.']);
        }
        $this->start = $start;
        $this->until = $until;
    }

    public function summary(): array
    {
        return DB::transaction(function () {
            $counts = array_fill_keys(['verified', 'estimated', 'transcription', 'unknown', 'disputed', 'pending', 'held'], 0);
            $verifiedRevenue = $verifiedCost = $estimatedRevenue = $estimatedCost = $revenue = $exposure = 0;
            $oldest = null;
            foreach ($this->classified() as [$order, $state]) {
                // Pending yang tidak dapat direkonsiliasi tetap pending di atas batas pada hitungan uang.
                $counts[$order->status === 'pending' && $state === 'disputed' ? 'held' : $state]++;
                if ($state !== 'verified') {
                    $since = $order->status === 'pending' ? $order->created_at : $order->finalized_at;
                    if (! $oldest || $since < $oldest) {
                        $oldest = $since;
                    }
                }
                if ($order->status === 'pending') {
                    continue;
                }
                // Bagian yang dikembalikan bukan pendapatan, dan modalnya juga sudah kembali.
                [$sale, $cost] = [$order->price - $order->refunded_amount, $order->cost - $order->refunded_cost];
                $revenue = self::add($revenue, $sale);
                if ($state === 'verified') {
                    $verifiedRevenue = self::add($verifiedRevenue, $sale);
                    $verifiedCost = self::add($verifiedCost, $cost);
                } else {
                    $exposure = self::add($exposure, $cost);
                    if (in_array($state, ['estimated', 'transcription'], true)) {
                        $estimatedRevenue = self::add($estimatedRevenue, $sale);
                        $estimatedCost = self::add($estimatedCost, $cost);
                    }
                }
            }
            $profit = $verifiedRevenue - $verifiedCost;

            return [
                'revenue' => $revenue, 'verifiedRevenue' => $verifiedRevenue, 'verifiedCost' => $verifiedCost,
                'verifiedProfit' => $profit, 'margin' => $verifiedRevenue > 0 ? $profit / $verifiedRevenue * 100 : null,
                'unverifiedRevenue' => $revenue - $verifiedRevenue, 'exposure' => $exposure,
                'estimatedRevenue' => $estimatedRevenue, 'estimatedCost' => $estimatedCost,
                'provisionalProfit' => $estimatedRevenue - $estimatedCost,
                'unverifiedCount' => $counts['estimated'] + $counts['transcription'] + $counts['unknown'] + $counts['disputed'],
                'pending' => $counts['pending'] + $counts['held'], 'counts' => $counts, 'oldest' => $oldest ? CarbonImmutable::parse($oldest, 'UTC') : null,
            ] + $this->unfinalized();
        });
    }

    /** Anomali di luar periode: sukses tanpa waktu selesai tidak bisa diakui pada tanggal mana pun. */
    private function unfinalized(): array
    {
        $query = DB::table('transactions')->where('environment', TradingMode::current())->where('mode', 'production')
            ->where('status', 'success')->whereNull('finalized_at');
        $count = (clone $query)->count();

        return [
            'unfinalizedSuccessCount' => $count,
            'unfinalizedSuccess' => $count ? $query->orderBy('id')->limit(5)->get(['id', 'trx_id']) : collect(),
        ];
    }

    /** Urut berdasarkan waktu pengakuan, atau waktu dibuat untuk pending di atas batas. */
    public function queue(int $page = 1): Paginator
    {
        $page = max(1, min($page, self::MAX_PAGE));

        return DB::transaction(function () use ($page) {
            $size = self::PAGE_SIZE;
            $skip = ($page - 1) * $size;
            $states = [];
            foreach ($this->classified(true) as [$order, $state]) {
                if (! isset(self::REASONS[$state]) || $skip-- > 0) {
                    continue;
                }
                $states[$order->id] = $state;
                if (count($states) > $size) {
                    break;
                }
            }
            // Ambil hanya kolom aman. Jangan teruskan model transaksi atau bukti mentah ke Blade.
            $details = DB::table('transactions as t')
                ->leftJoin('users as u', 't.user_id', '=', 'u.id')
                ->leftJoin('products as p', 't.product_id', '=', 'p.id')
                ->leftJoin('supplier_products as sp', 't.supplier_product_id', '=', 'sp.id')
                ->whereIn('t.id', array_keys($states))
                ->get(['t.id', 't.trx_id', 't.status', 't.cost', 't.created_at', 't.finalized_at', 'p.name as product', 'u.name as member', 'sp.supplier'])
                ->keyBy('id');
            $items = [];
            foreach ($states as $id => $state) {
                $row = $details->get($id);
                $since = $row?->status === 'pending' ? $row->created_at : $row?->finalized_at;
                // Baris dapat berubah di antara dua kueri pada isolasi READ COMMITTED.
                if (! $since) {
                    continue;
                }
                $row->state = $state;
                $row->reason = $row->status === 'pending' && $state === 'disputed'
                    ? 'Bukti pemasok ditolak, biaya tidak dapat direkonsiliasi' : self::REASONS[$state];
                $row->since = CarbonImmutable::parse($since, 'UTC')->timezone('Asia/Jakarta');
                $items[] = $row;
            }

            // Halaman terakhir tidak menawarkan halaman berikutnya yang pasti ditolak.
            if ($page === self::MAX_PAGE) {
                $items = array_slice($items, 0, $size);
            }

            return new Paginator($items, $size, $page, ['pageName' => 'cost_page', 'path' => Paginator::resolveCurrentPath()]);
        });
    }

    private static function add(int $total, int $amount): int
    {
        if ($amount < 0 || $total > PHP_INT_MAX - $amount) {
            throw new H2hException('99', 'Nilai laporan di luar batas. Periksa data sumber.', 503);
        }

        return $total + $amount;
    }

    private const REJECTED_EVIDENCE = ['conflict', 'buyer_mismatch', 'expired'];

    private const AUDIT_ACTIONS = [
        'transaction.conflict', 'transaction.review_required', 'transaction.success_review', 'transaction.excess_cost_reconciled',
    ];

    /** Satu snapshot. Kandidat tanpa bukti dan tanpa audit tidak memerlukan pembacaan lanjutan. */
    private function classified(bool $queue = false): \Generator
    {
        $orders = DB::table('transactions')->where('environment', TradingMode::current())->where('mode', 'production');
        $range = function ($query, $status, $field) {
            return $query->where('status', $status)->where($field, '>=', $this->start->utc())
                ->where($field, '<', $this->until->addDay()->utc());
        };
        $orders->select(['id', 'price', 'cost', 'refunded_amount', 'refunded_cost', 'status', 'created_at', 'finalized_at', 'max_cost', 'conflict_at', 'evidence_count']);
        // Pesanan berbukti selalu diperiksa. Penanda audit dan bukti yatim hanya dicari untuk yang tanpa bukti.
        // CASE mencegah pencarian indeks sama sekali; syarat di dalam subkueri tidak mencegahnya.
        foreach ([
            'audit_id' => DB::table('audit_logs')->select('id')->where('subject_type', 'transaction')
                ->whereColumn('subject_id', 'transactions.id')->whereIn('action', self::AUDIT_ACTIONS)->limit(1),
            'orphan_id' => DB::table('supplier_evidence')->select('id')->whereColumn('transaction_id', 'transactions.id')
                ->whereIn('classification', self::REJECTED_EVIDENCE)->limit(1),
        ] as $alias => $lookup) {
            $orders->selectRaw("CASE WHEN evidence_count = 0 THEN ({$lookup->toSql()}) END AS {$alias}", $lookup->getBindings());
        }
        $success = $range(clone $orders, 'success', 'finalized_at')->addSelect('finalized_at as moment');
        $pending = $range(clone $orders, 'pending', 'created_at')->addSelect('created_at as moment');
        if ($queue) {
            // Pending biasa tidak pernah masuk antrean. Jangan ikut diurutkan.
            $pending->whereExists(DB::table('audit_logs')->selectRaw('1')->where('subject_type', 'transaction')
                ->whereColumn('subject_id', 'transactions.id')->where('action', 'transaction.review_required'));
        }
        $rows = $success->unionAll($pending);
        if ($queue) {
            $rows->orderBy('moment')->orderBy('id');
        }
        // Halaman pertama antrean biasanya cukup dari kelompok kecil. Antrean jarang dibaca per 500.
        foreach (self::batches($rows->cursor(), $queue ? 100 : 1000, $queue ? 500 : 1000) as $chunk) {
            $inspect = $chunk->filter(fn ($row) => $row->audit_id !== null || $row->conflict_at !== null
                || $row->cost > $row->max_cost || $row->evidence_count > 0)->pluck('id')->all();
            $states = $inspect ? $this->classifications($inspect) : [];
            foreach ($chunk as $row) {
                yield [$row, $row->orphan_id !== null && $row->status === 'success' ? 'disputed'
                    : $states[$row->id] ?? ($row->status === 'pending' ? 'pending' : 'unknown')];
            }
        }
    }

    private static function batches(iterable $rows, int $first, int $rest): \Generator
    {
        $batch = [];
        $size = $first;
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === $size) {
                yield collect($batch);
                $batch = [];
                $size = $rest;
            }
        }
        if ($batch) {
            yield collect($batch);
        }
    }

    /**
     * Jurnal audit untuk satu batch pesanan. MySQL dan MariaDB dapat salah menaksir daftar ratusan ID
     * lalu memindai seluruh audit_logs, sehingga indeksnya dipaksa. Petunjuk ini hanya memengaruhi cara
     * baca, bukan baris yang cocok. Laravel tidak mendukungnya untuk PostgreSQL dan akan melempar galat.
     */
    private function batchAuditLogs(array $batch): Builder
    {
        $query = DB::table('audit_logs');
        if (in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            $query->forceIndex('audit_subject_action');
        }

        return $query->where('subject_type', 'transaction')->whereIntegerInRaw('subject_id', $batch)
            ->whereIn('action', self::AUDIT_ACTIONS);
    }

    /** Baca semua pembanding secara batch. Data yang hilang di antara kueri selalu gagal tertutup. */
    private function classifications(array $batch): array
    {
        $states = [];
        $transactions = DB::table('transactions')->whereIntegerInRaw('id', $batch)->get(['id', 'trx_id', 'user_id', 'product_id', 'environment',
            'status', 'cost', 'price', 'refunded_amount', 'refunded_cost', 'max_cost', 'destination', 'zone', 'quantity', 'extra_data', 'service_snapshot', 'supplier_product_id', 'send_token', 'buyer_hash', 'evidence_count',
            'conflict_at', 'finalized_at', 'created_at'])->keyBy('id');
        $logs = $this->batchAuditLogs($batch)->get(['subject_id', 'action', 'after'])->groupBy('subject_id');
        $success = $transactions->filter(fn ($o) => $o->status === 'success');
        $evidenced = $success->filter(fn ($o) => $o->evidence_count > 0)->keys()->all();
        $attempts = TransactionAttempt::whereIntegerInRaw('transaction_id', $evidenced)->get()->sortBy('id')->groupBy('transaction_id');
        $anchors = DB::table('supplier_evidence_anchors')->whereIntegerInRaw('transaction_id', $evidenced)->get()->keyBy('transaction_id');
        // Pending di atas batas juga memerlukan buktinya untuk tahu apakah masih dapat direkonsiliasi.
        $held = $transactions->filter(fn ($o) => $o->status === 'pending' && $o->evidence_count > 0
            && $logs->get($o->id, collect())->contains('action', 'transaction.review_required'))->keys()->all();
        $proofs = DB::table('supplier_evidence')->whereIntegerInRaw('transaction_id', [...$evidenced, ...$held])
            ->orderBy('sequence')->get()->groupBy('transaction_id');
        $ledger = DB::table('balance_mutations')->where('reference_type', 'transaction')->whereIntegerInRaw('reference_id', $success->keys()->all())
            ->get(['reference_id', 'type', 'user_id', 'amount'])->groupBy('reference_id');
        $sellers = DB::table('supplier_products')->whereIntegerInRaw('id', $success->pluck('supplier_product_id')->filter()->unique()->values()->all())
            ->get(['id', 'product_id', 'supplier', 'buyer_sku_code'])->keyBy('id');
        $excess = $success->filter(fn ($o) => $o->cost > $o->max_cost)->keys()->all();
        $grants = ApprovalGrant::reconciledCosts($excess);
        $operator = ApprovalGrant::executedPayloads($proofs->flatten(1)->where('trust', SupplierEvidence::TRANSCRIPTION)
            ->pluck('approval_id')->filter()->unique()->values()->all(), 'transaction.evidence');
        foreach ($transactions as $id => $order) {
            $states[$id] = $this->classify((new Transaction)->newFromBuilder($order), $logs->get($id, collect()), $attempts->get($id, collect()),
                $anchors->get($id), $proofs->get($id, collect())->all(), $grants[$id] ?? null, $ledger->get($id, collect()),
                $sellers->get($order->supplier_product_id), $operator);
        }

        return $states;
    }

    private function classify(Transaction $order, Collection $logs, Collection $attempts, ?object $anchor, array $rows, ?array $grant,
        Collection $ledger, ?object $seller, array $operator): string
    {
        $reviews = $logs->where('action', 'transaction.review_required');
        $rejected = collect($rows)->contains(fn ($row) => in_array($row->classification, self::REJECTED_EVIDENCE, true));
        if ($order->status === 'pending') {
            if (! $reviews->contains(fn ($log) => (json_decode($log->after ?? '', true)['reason'] ?? null) === 'above_max_cost')) {
                return 'pending';
            }

            // Sama dengan excessCost(): bukti ditolak pada upaya mana pun menutup rekonsiliasi.
            return $rejected ? 'disputed' : 'held';
        }
        // Konflik yang dapat dibuktikan didahulukan, juga bila rantai atau hitungan bukti sudah rusak.
        if ($order->conflict_at || $logs->contains('action', 'transaction.conflict') || $rejected
            || (($reviews->isNotEmpty() || $order->cost > $order->max_cost || $logs->contains('action', 'transaction.excess_cost_reconciled')) && ! $grant)
            || ($grant && ! $logs->contains(fn ($log) => $log->action === 'transaction.excess_cost_reconciled'
                && (json_decode($log->after ?? '', true)['approval_id'] ?? null) === $grant['approval_id']))) {
            return 'disputed';
        }
        // Debit awal selalu bruto. Sukses parsial hanya boleh mempunyai kredit yang sebanding dengan bukti pemasok.
        $purchase = $ledger->firstWhere('type', 'purchase');
        if ($ledger->contains('type', 'refund')
            || ($purchase && ((int) $purchase->user_id !== (int) $order->user_id || (int) $purchase->amount !== -$order->price))) {
            return 'disputed';
        }
        $partial = $ledger->firstWhere('type', 'partial_refund');
        if ($order->refunded_amount !== (int) $partial?->amount || ($partial && (int) $partial->user_id !== (int) $order->user_id)
            || ($order->refunded_cost === 0) !== ($order->refunded_amount === 0)
            || ($order->refunded_cost !== 0 && ($order->quantity === null || $order->refunded_cost < 0 || $order->refunded_cost >= $order->cost
                || $order->cost > $order->price || $order->price > H2hPricing::MAX_PRICE
                || $order->refunded_amount !== H2hPricing::share($order->price, $order->refunded_cost, $order->cost)))) {
            return 'disputed';
        }
        if (! $purchase || $order->price <= 0) {
            return 'unknown';
        }
        $estimated = false;
        $returned = 0;
        foreach ($logs->where('action', 'transaction.success_review') as $log) {
            $issues = json_decode($log->after ?? '', true)['issues'] ?? null;
            if (! is_array($issues)) {
                return 'unknown';
            }
            if (isset($issues['price'])) {
                if ($issues['price'] !== 'unverified') {
                    return 'disputed';
                }
                $estimated = true;
            }
        }
        $attempt = $attempts->last();
        $transcribed = $attempt?->trust === SupplierEvidence::TRANSCRIPTION;
        // Data lama tanpa status kirim hanya sah untuk jalur bukti alternatif, sama dengan evidenceTarget().
        if (! $attempt || $attempt->result !== 'success'
            || ! ($attempt->send_state === AttemptEvidence::STARTED || ($transcribed && $attempt->send_state === null))
            || $order->send_token !== null || ! $order->supplier_product_id || $order->supplier_product_id !== $attempt->supplier_product_id
            || ! $seller || (int) $seller->product_id !== (int) $order->product_id || $seller->supplier === 'sandbox'
            || $seller->buyer_sku_code !== ($attempt->request['buyer_sku_code'] ?? null)
            || $attempts->slice(0, -1)->contains(fn ($a) => $a->result !== 'failed')) {
            return $estimated ? 'estimated' : 'unknown';
        }
        if (count($rows) !== (int) $order->evidence_count || ! $anchor
            || ($rows = SupplierEvidence::verifyChain($order->id, $anchor, $rows)) === null) {
            return 'unknown';
        }
        $covered = [];
        $signed = null;
        $approved = false;
        $unusable = false;
        foreach ($rows as $row) {
            $covered[$row->transaction_attempt_id] = true;
            if (! in_array($row->classification, ['acknowledged', 'pending', 'failed', 'success'], true)) {
                return 'unknown';
            }
            if ($row->classification !== 'success') {
                continue;
            }
            if ((int) $row->transaction_attempt_id !== $attempt->id || $row->provider_ref !== $attempt->supplier_ref_id) {
                return 'disputed';
            }
            if ($row->trust === SupplierEvidence::VERIFIED) {
                if (! in_array($row->source, ['send', 'check', 'callback', 'stale_first', 'stale_check'], true)
                    || AttemptEvidence::result($order, $attempt, $row->data) !== 'success') {
                    return 'unknown';
                }
                $raw = $row->data['price'] ?? null;
                $price = TransactionProcessor::providerPrice($raw);
                if ($price !== null && $price !== $order->cost) {
                    return 'disputed';
                }
                $returned = max($returned, (int) ($row->data['refunded_amount'] ?? 0));
                if ($price !== null) {
                    $signed ??= $row;
                } elseif ($raw !== null && ! $estimated) {
                    // Nilai tidak terbaca bukan sekadar duplikat tanpa harga.
                    $unusable = true;
                }
            } elseif (! $transcribed) {
                return 'disputed';
            } else {
                $approved = $approved || $this->approvedStatement($order, $attempt, $row, $operator);
            }
        }
        if ($returned !== $order->refunded_cost) {
            return 'disputed';
        }
        if ($unusable) {
            return 'unknown';
        }
        if ($transcribed) {
            return $approved ? 'transcription' : 'unknown';
        }
        if ($estimated) {
            return 'estimated';
        }
        // Callback tanpa harga tidak membatalkan bukti harga sebelumnya, tetapi juga tidak membuktikan apa pun.
        if (! $signed || $attempt->approval_id || ($order->environment === 'live' && ! $order->buyer_hash)
            || array_diff($attempts->pluck('id')->all(), array_keys($covered))
            || TransactionProcessor::providerPrice($attempt->raw_response['price'] ?? null) !== $order->cost
            || ! AttemptEvidence::verified($order, $attempt, 'success', $rows)) {
            return 'unknown';
        }
        foreach ($attempts->slice(0, -1) as $prior) {
            if (! AttemptEvidence::verified($order, $prior, 'failed', $rows)) {
                return 'unknown';
            }
        }
        if ($grant && (($grant['transaction_id'] ?? null) !== $order->id || $grant['member_id'] !== $order->user_id
            || $grant['attempt_id'] !== $attempt->id || $grant['buyer_hash'] !== $order->buyer_hash
            || $grant['supplier_product_id'] !== $order->supplier_product_id || $grant['supplier_ref'] !== $attempt->supplier_ref_id
            || $grant['provider_sku'] !== $attempt->request['buyer_sku_code'] || $grant['sale_price'] !== $order->price
            || $grant['actual_cost'] !== $order->cost || $grant['max_cost'] !== $order->max_cost
            || $grant['evidence_id'] !== (int) $signed->id || $grant['evidence_hash'] !== $signed->chain_hash)) {
            return 'disputed';
        }

        return 'verified';
    }

    /** Baris transkripsi harus berasal dari persetujuan bukti dua admin yang sudah dijalankan untuk upaya ini. */
    private function approvedStatement(Transaction $order, TransactionAttempt $attempt, object $row, array $operator): bool
    {
        $grant = $operator[(int) $row->approval_id] ?? null;
        $statement = $row->data['statement'] ?? null;

        return $row->trust === SupplierEvidence::TRANSCRIPTION && $row->source === 'dual_control'
            && (int) $row->approval_id === (int) $attempt->approval_id && $grant && $grant['target'] === $order->id
            && ($grant['data']['attempt_id'] ?? null) === $attempt->id && ($grant['data']['result'] ?? null) === 'success'
            && is_array($statement) && ($statement['status'] ?? null) === 'Sukses'
            && AttemptEvidence::matches($order, $attempt, $statement);
    }
}
