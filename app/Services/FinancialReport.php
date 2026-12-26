<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Services\Suppliers\AttemptEvidence;
use App\Services\Suppliers\SupplierEvidence;
use Carbon\CarbonImmutable;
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
                $counts[$state]++;
                if ($state !== 'verified') {
                    $since = $order->status === 'pending' ? $order->created_at : $order->finalized_at;
                    if (! $oldest || $since < $oldest) {
                        $oldest = $since;
                    }
                }
                if ($order->status === 'pending') {
                    continue;
                }
                $revenue = self::add($revenue, $order->price);
                if ($state === 'verified') {
                    $verifiedRevenue = self::add($verifiedRevenue, $order->price);
                    $verifiedCost = self::add($verifiedCost, $order->cost);
                } else {
                    $exposure = self::add($exposure, $order->cost);
                    if (in_array($state, ['estimated', 'transcription'], true)) {
                        $estimatedRevenue = self::add($estimatedRevenue, $order->price);
                        $estimatedCost = self::add($estimatedCost, $order->cost);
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
            ];
        });
    }

    /** Urut berdasarkan waktu pengakuan, atau waktu dibuat untuk pending di atas batas. */
    public function queue(int $page = 1): Paginator
    {
        return DB::transaction(function () use ($page) {
            $size = 25;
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
                ->get(['t.id', 't.trx_id', 't.cost', 't.created_at', 't.finalized_at', 'p.name as product', 'u.name as member', 'sp.supplier'])
                ->keyBy('id');
            $items = [];
            foreach ($states as $id => $state) {
                $row = $details->get($id);
                $row->state = $state;
                $row->reason = self::REASONS[$state];
                $row->since = CarbonImmutable::parse($state === 'held' ? $row->created_at : $row->finalized_at, 'UTC')->timezone('Asia/Jakarta');
                $items[] = $row;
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
        $orders->select(['id', 'price', 'cost', 'status', 'created_at', 'finalized_at', 'max_cost', 'conflict_at', 'evidence_count'])
            ->selectSub(DB::table('audit_logs')->select('id')->where('subject_type', 'transaction')
                ->whereColumn('subject_id', 'transactions.id')->whereIn('action', self::AUDIT_ACTIONS)->limit(1), 'audit_id');
        $success = $range(clone $orders, 'success', 'finalized_at')->addSelect('finalized_at as moment');
        $pending = $range(clone $orders, 'pending', 'created_at')->addSelect('created_at as moment');
        $ids = $success->unionAll($pending);
        if ($queue) {
            $ids->orderBy('moment')->orderBy('id');
        }
        foreach ($ids->cursor()->chunk($queue ? 100 : 1000) as $chunk) {
            $inspect = $chunk->filter(fn ($row) => $row->audit_id !== null || $row->conflict_at !== null
                || $row->cost > $row->max_cost || $row->evidence_count > 0)->pluck('id')->all();
            $states = $inspect ? $this->classifications($inspect) : [];
            foreach ($chunk as $row) {
                yield [$row, $states[$row->id] ?? ($row->status === 'pending' ? 'pending' : 'unknown')];
            }
        }
    }

    private function classifications(array $batch): array
    {
        $states = [];
        $transactions = DB::table('transactions')->whereIntegerInRaw('id', $batch)->get(['id', 'trx_id', 'user_id', 'product_id', 'status', 'cost', 'price', 'max_cost',
            'destination', 'zone', 'supplier_product_id', 'send_token', 'buyer_hash', 'evidence_count', 'conflict_at', 'finalized_at', 'created_at'])->keyBy('id');
        $logs = DB::table('audit_logs')->where('subject_type', 'transaction')->whereIntegerInRaw('subject_id', $batch)
            ->whereIn('action', self::AUDIT_ACTIONS)
            ->get(['subject_id', 'action', 'after'])->groupBy('subject_id');
        $evidenced = $transactions->filter(fn ($o) => $o->status === 'success' && $o->evidence_count > 0)->keys()->all();
        $attempts = TransactionAttempt::whereIntegerInRaw('transaction_id', $evidenced)->get()->sortBy('id')->groupBy('transaction_id');
        $anchors = DB::table('supplier_evidence_anchors')->whereIntegerInRaw('transaction_id', $evidenced)->get()->keyBy('transaction_id');
        $proofs = DB::table('supplier_evidence')->whereIntegerInRaw('transaction_id', $evidenced)->orderBy('sequence')->get()->groupBy('transaction_id');
        $excess = $transactions->filter(fn ($o) => $o->status === 'success' && $o->cost > $o->max_cost)->keys()->all();
        $grants = $excess ? ApprovalGrant::reconciledCosts($excess) : [];
        foreach ($batch as $id) {
            $order = $transactions->get($id);
            $states[$id] = $this->classify((new Transaction)->newFromBuilder($order), $logs->get($id, collect()), $attempts->get($id, collect()),
                $anchors->get($id), $proofs->get($id, collect())->all(), $grants[$id] ?? null);
        }

        return $states;
    }

    private function classify(Transaction $order, Collection $logs, Collection $attempts, ?object $anchor, array $rows, ?array $grant): string
    {
        $review = $logs->firstWhere('action', 'transaction.review_required');
        if ($order->status === 'pending') {
            return $review && (json_decode($review->after, true)['reason'] ?? null) === 'above_max_cost' ? 'held' : 'pending';
        }
        if ($order->conflict_at || $logs->contains('action', 'transaction.conflict')
            || (($review || $order->cost > $order->max_cost || $logs->contains('action', 'transaction.excess_cost_reconciled')) && ! $grant)) {
            return 'disputed';
        }
        $estimated = false;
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
        if (! $attempt || $attempt->result !== 'success' || $attempt->send_state !== AttemptEvidence::STARTED
            || $order->send_token !== null || ! $order->supplier_product_id || $order->supplier_product_id !== $attempt->supplier_product_id
            || $attempts->slice(0, -1)->contains(fn ($a) => $a->result !== 'failed')) {
            return $estimated ? 'estimated' : 'unknown';
        }
        if (count($rows) !== (int) $order->evidence_count || ! $anchor
            || ($rows = SupplierEvidence::verifyChain($order->id, $anchor, $rows)) === null) {
            return 'unknown';
        }
        $covered = [];
        $signed = null;
        foreach ($rows as $row) {
            $covered[$row->transaction_attempt_id] = true;
            if (in_array($row->classification, ['conflict', 'buyer_mismatch', 'expired'], true)) {
                return 'disputed';
            }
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
                $price = TransactionProcessor::providerPrice($row->data['price'] ?? null);
                if ($price !== null && $price !== $order->cost) {
                    return 'disputed';
                }
                if ($price === null && ! $estimated) {
                    return 'unknown';
                }
                $signed ??= $row;
            } elseif ($attempt->trust !== SupplierEvidence::TRANSCRIPTION) {
                return 'disputed';
            }
        }
        if ($attempt->trust === SupplierEvidence::TRANSCRIPTION) {
            return 'transcription';
        }
        if ($estimated) {
            return 'estimated';
        }
        if (! $signed || $attempt->approval_id || array_diff($attempts->pluck('id')->all(), array_keys($covered))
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
}
