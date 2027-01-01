<?php

namespace App\Actions;

use App\Models\Announcement;
use App\Models\BalanceMutation;
use App\Models\Category;
use App\Models\Deposit;
use App\Models\MemberTransfer;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminBulkCatalog;
use App\Services\AdminReconciliationService;
use App\Services\AdminWebhookHistory;
use App\Services\CompanyService;
use App\Services\Deposits\BinancePay;
use App\Services\Deposits\DepositAmounts;
use App\Services\Deposits\DepositSettlement;
use App\Services\FinancialReport;
use App\Services\H2hPricing;
use App\Services\ServiceReadiness;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SupplierRegistry;
use App\Services\TradingMode;
use App\Services\WalletService;
use App\Support\AuditLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class AdminPanel
{
    public const TREND_DAYS = 14;

    /** @return array{ready: int, at: ?Carbon, issue: ?string} */
    private function source(string $mode): array
    {
        $synced = DB::table('catalog_syncs')->where('source', SupplierRegistry::OMNISAKU)->where('environment', $mode)
            ->where('status', 'success')->max('created_at');

        return ['ready' => Product::where('environment', $mode)->where('status', 'active')->count(),
            'at' => $synced === null ? null : Carbon::parse($synced), 'issue' => OmnisakuDriver::issue()];
    }

    public function dashboard(array $filters = []): array
    {
        $mode = TradingMode::current();
        $orders = Transaction::where('environment', $mode)->where('mode', 'production');
        $local = now('Asia/Jakarta');
        $today = $local->copy()->startOfDay()->utc();
        $operationsFrom = $today->copy()->subDays(30);
        $orders->where('created_at', '>=', $operationsFrom)->where('created_at', '<', $today->copy()->addDay());
        $stale = SupplierRegistry::overdue(clone $orders);
        $snapshot = json_decode(DB::table('settings')->where('key', 'supplier_balance')->value('value') ?? 'null', true);

        // Ambil jumlah member, tiket, voucher dan deposit dalam satu kueri.
        $summary = User::where('role', 'member')
            ->selectRaw('COUNT(*) AS members, COUNT(partner_code) AS premium')
            ->selectSub(MemberTransfer::where('status', 'held')->where('expires_at', '<=', now())->selectRaw('COUNT(*)'), 'overdue')
            ->selectSub(DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->selectRaw('COUNT(*)'), 'jobs')
            ->selectSub(DB::table('webhook_deliveries')->where('updated_at', '>=', now()->subDay())->whereNull('delivered_at')
                ->whereNull('next_retry_at')->selectRaw('COUNT(*)'), 'webhooks')
            ->tap(fn ($query) => AdminTodo::select($query->getQuery(), $mode))
            ->toBase()->first();
        $report = new FinancialReport($filters);
        $trend = $this->trend(clone $orders, $today);

        return [
            'counts' => end($trend)['counts'],
            'trend' => $trend,
            'report' => $report,
            'finance' => $report->summary(),
            'operationsFrom' => $operationsFrom->copy()->timezone('Asia/Jakarta')->toDateString(),
            'stale' => $stale->count(),
            'openAlerts' => (int) $summary->fraud,
            'lastScan' => ServiceReadiness::lastScan(),
            'source' => SupplierRegistry::primary() === SupplierRegistry::OMNISAKU ? $this->source($mode) : null,
            'balance' => TradingMode::ordersEnabled() && ($snapshot['environment'] ?? null) === $mode ? $snapshot : null,
            'members' => (int) $summary->members,
            'premium' => (int) $summary->premium,
            'waitingTickets' => (int) $summary->tickets,
            'approvals' => (int) $summary->approvals,
            'failedJobs' => (int) $summary->jobs,
            'failedWebhooks' => (int) $summary->webhooks,
            'overdueVouchers' => (int) $summary->overdue,
            'deposits' => (int) $summary->deposits,
            'orders' => $orders->with('user')->withServiceBrand()->where(fn ($q) => $q->where('needs_review', true)
                ->orWhere(fn ($q) => SupplierRegistry::overdue($q)))
                ->oldest('id')->limit(10)->get(),
        ];
    }

    /**
     * Satu kueri untuk 14 hari kalender WIB. Batas harinya dikirim sebagai parameter, jadi tidak bergantung
     * pada fungsi tanggal milik basis data tertentu.
     *
     * @return list<array{day: Carbon, counts: array<string, int>, total: int, sales: int}>
     */
    private function trend(Builder $orders, Carbon $today): array
    {
        $start = $today->copy()->subDays(self::TREND_DAYS - 1);
        $days = [];
        $case = '';
        $limits = [];
        for ($i = 0; $i < self::TREND_DAYS; $i++) {
            $day = $start->copy()->addDays($i);
            $days[$i] = ['day' => $day->copy()->timezone('Asia/Jakarta'), 'counts' => ['success' => 0, 'pending' => 0, 'failed' => 0], 'total' => 0, 'sales' => 0];
            if ($i < self::TREND_DAYS - 1) {
                $case .= " WHEN created_at < ? THEN $i";
                $limits[] = $day->copy()->addDay();
            }
        }
        $rows = $orders->where('created_at', '>=', $start)->toBase()
            ->selectRaw("CASE$case ELSE ".(self::TREND_DAYS - 1).' END AS bucket, status, COUNT(*) AS total, SUM(price - refunded_amount) AS sales', $limits)
            ->groupBy('bucket', 'status')->get();
        foreach ($rows as $row) {
            $days[$row->bucket]['counts'][$row->status] = (int) $row->total;
            $days[$row->bucket]['total'] += (int) $row->total;
            $days[$row->bucket]['sales'] += $row->status === 'success' ? (int) $row->sales : 0;
        }

        return $days;
    }

    public function announcements(): array
    {
        return ['announcements' => Announcement::with('author:id,name')->latest('id')->paginate(20),
            'levels' => Announcement::LEVELS];
    }

    public function members(array $filters): array
    {
        return ['members' => User::with('balance')->where('role', 'member')
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%$q%")->orWhere('email', 'like', "%$q%")))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(isset($filters['premium']), fn ($query) => $filters['premium']
                ? $query->whereNotNull('partner_code') : $query->whereNull('partner_code'))
            ->latest('id')->paginate(20)->withQueryString()];
    }

    public function transfers(array $filters): array
    {
        $time = now();
        $status = $filters['status'] ?? null;
        $history = MemberTransfer::query()
            ->when($filters['member'] ?? null, fn ($query, $id) => $query->where(fn ($q) => $q
                ->where('sender_id', $id)->orWhere('recipient_id', $id)))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind));
        if ($status === 'overdue') {
            $history->where('status', 'held')->where('expires_at', '<=', $time);
        } elseif ($status) {
            $history->where('status', $status);
        }
        if ($ref = $filters['reference'] ?? null) {
            [$prefix, $id] = explode('-', strtoupper($ref));
            $history->whereKey((int) $id)->where('kind', $prefix === 'VCR' ? 'voucher' : 'transfer');
        }

        return [
            'history' => $history->latest('id')->paginate(20)->withQueryString(),
            'transferEnabled' => WalletService::transfersEnabled(),
            'observedAt' => $time,
            'held' => MemberTransfer::where('status', 'held')->where('kind', 'voucher')
                ->selectRaw('COUNT(*) AS total, COALESCE(SUM(amount), 0) AS amount,
                    COUNT(CASE WHEN expires_at <= ? THEN 1 END) AS overdue', [$time])->first(),
        ];
    }

    public function member(User $member): array
    {
        abort_unless($member->role === 'member', 404);

        return [
            'member' => $member->load('balance'),
            'mutations' => BalanceMutation::where('user_id', $member->id)->latest('id')->paginate(15),
            'orders' => Transaction::with('user')->withServiceBrand()->where('user_id', $member->id)->latest('id')->limit(10)->get(),
            'deposits' => Deposit::where('user_id', $member->id)->latest('id')->limit(10)->get(),
        ];
    }

    public function orders(array $filters): array
    {
        return ['orders' => $this->orderQuery($filters)->withServiceBrand()->latest('id')->paginate(20)->withQueryString()];
    }

    /** Seluruh hasil saringan, dibaca bertahap. Bukan hanya halaman yang sedang tampil. */
    public function orderRows(array $filters): LazyCollection
    {
        return $this->orderQuery($filters)->lazyByIdDesc(500)->map(fn (Transaction $order) => [
            $order->created_at->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'), $order->trx_id, $order->ref_id, $order->user?->name,
            $order->sku, $order->destination, $order->zone, $order->price, $order->cost, $order->status, $order->sn,
        ]);
    }

    private function orderQuery(array $filters): Builder
    {
        return Transaction::with('user')->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
            ->where('ref_id', 'like', "%$q%")->orWhere('trx_id', 'like', "%$q%")->orWhere('destination', $q)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['mode'] ?? null, fn ($query, $mode) => $query->where('mode', $mode))
            ->when($filters['today'] ?? null, fn ($query) => $query->where('created_at', '>=', now('Asia/Jakarta')->startOfDay()->utc())
                ->where('created_at', '<', now('Asia/Jakarta')->addDay()->startOfDay()->utc()))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', Carbon::parse($from, 'Asia/Jakarta')->startOfDay()->utc()))
            ->when($filters['until'] ?? null, fn ($query, $until) => $query->where('created_at', '<', Carbon::parse($until, 'Asia/Jakarta')->startOfDay()->addDay()->utc()))
            ->when($filters['review'] ?? null, fn ($query) => $query->where('needs_review', true))
            ->when($filters['stale'] ?? null, fn ($query) => SupplierRegistry::overdue($query));
    }

    public function order(Transaction $order, bool $retryOnly = false): array
    {
        return [
            'order' => $order->load(['user', 'product', 'attempts']),
            'entries' => BalanceMutation::where('reference_type', 'transaction')->where('reference_id', $order->id)->get(),
            'webhooks' => app(AdminWebhookHistory::class)->attempts($order, $retryOnly),
            'retryOnly' => $retryOnly,
        ];
    }

    public function deposits(array $filters, User $actor): array
    {
        $query = $this->depositQuery($filters);

        return [
            'settlements' => app(DepositSettlement::class)->byChannel($actor, $query),
            'deposits' => $query->latest('id')->paginate(20)->withQueryString(),
        ];
    }

    private function depositQuery(array $filters): Builder
    {
        $reference = $filters['q'] ?? null;

        return Deposit::with('user:id,name,email')
            ->select([
                'id', 'user_id', 'merchant_ref', 'gateway_ref', 'method', 'amount', 'fee',
                'quote_id', 'terms_accepted_at', 'manual_submitted_at', 'admin_fee', 'merchant_fee', 'deduction_bps', 'deduction', 'unique_code',
                'status', 'needs_review', 'created_at', 'expired_at', 'paid_at',
            ])
            ->when($filters['deposit_id'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->when(filled($reference), fn ($query) => $query->where(fn ($query) => $query
                ->where('merchant_ref', 'like', "%$reference%")->orWhere('gateway_ref', $reference)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['review'] ?? null, fn ($query) => $query->awaitingReview())
            ->when($filters['from'] ?? null, fn ($query, $from) => $query
                ->where('created_at', '>=', Carbon::parse($from, 'Asia/Jakarta')->startOfDay()->utc()))
            ->when($filters['until'] ?? null, fn ($query, $until) => $query
                ->where('created_at', '<', Carbon::parse($until, 'Asia/Jakarta')->addDay()->startOfDay()->utc()));
    }

    public function depositRows(array $filters): LazyCollection
    {
        return $this->depositQuery($filters)->lazyByIdDesc(500)->map(fn (Deposit $deposit) => [
            $deposit->created_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            $deposit->merchant_ref, $deposit->gateway_ref, $deposit->user?->name, $deposit->user?->email,
            $deposit->method, $deposit->amount, $deposit->fee, $deposit->status, $deposit->needs_review ? 'Ya' : 'Tidak',
            $deposit->expired_at->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            $deposit->paid_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
            ...(! empty($filters['breakdown']) ? $this->depositFees($deposit) : []),
        ]);
    }

    private function depositFees(Deposit $deposit): array
    {
        $detail = DepositAmounts::stored($deposit);

        return [
            $detail?->nominal, $detail?->admin, $detail?->deduction, $detail?->bps,
            $detail?->total(), $deposit->method === BinancePay::METHOD ? null : $detail?->merchant,
            $deposit->method === BinancePay::METHOD ? null : $detail?->received(),
            $deposit->terms_accepted_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'), $detail?->unique,
        ];
    }

    public function products(array $filters): array
    {
        return $this->catalogList($filters, false);
    }

    public function bulkProducts(array $filters): array
    {
        return $this->catalogList($filters, true);
    }

    private function catalogList(array $filters, bool $bulk): array
    {
        $scope = $this->productQuery(array_diff_key($filters, array_flip(['brand', 'product', 'q'])))->withoutEagerLoads();
        $brands = (clone $scope)->whereNotNull('brand')->distinct()->orderBy('brand')->pluck('brand', 'brand')->all();
        $brand = $filters['brand'] ?? null;
        $choices = [];
        $batches = [];
        $batch = 1;
        if (isset($brands[$brand])) {
            $scope->where('brand', $brand);
            // Satu platform bisa berisi ribuan layanan. Jangan muat seluruh katalog ke setiap dropdown.
            $total = $scope->count();
            $size = 150;
            $last = intdiv($total + $size - 1, $size);
            $batch = min(max(1, (int) ($filters['batch'] ?? 1)), max(1, $last));
            for ($n = 1; $n <= $last; $n++) {
                $batches[$n] = (($n - 1) * $size + 1).'–'.min($n * $size, $total);
            }
            $choices = $scope->orderBy('name')->orderBy('id')->forPage($batch, $size)->get(['id', 'name', 'sku'])
                ->mapWithKeys(fn ($row) => [$row->id => $row->name.' · '.$row->sku])->all();
        } else {
            unset($filters['brand']);
        }
        if (! isset($choices[$filters['product'] ?? null])) {
            unset($filters['product']);
        }
        $query = $this->productQuery($filters)->orderBy('sku');

        return [
            'products' => $bulk ? $query->limit(AdminBulkCatalog::MAX_SELECTION + 1)->get() : $query->paginate(20)->withQueryString(),
            'categories' => $this->categories(),
            'picker' => compact('brands', 'choices', 'batches', 'batch', 'filters'),
        ];
    }

    private function productQuery(array $filters): Builder
    {
        return Product::with(['category', 'price', 'sellers'])->where('environment', TradingMode::current())
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
                ->where('sku', 'like', "%$q%")->orWhere('name', 'like', "%$q%")->orWhere('brand', 'like', "%$q%")))
            ->when($filters['status'] ?? null, fn ($query, $status) => $status === 'archived'
                ? $query->onlyTrashed() : $query->where('status', $status))
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->where('category_id', (int) $category))
            ->when(isset($filters['brand']), fn ($query) => $query->where('brand', $filters['brand']))
            ->when($filters['product'] ?? null, fn ($query, $id) => $query->whereKey($id));
    }

    public function categoryList(): array
    {
        $mode = TradingMode::current();

        return ['categories' => Category::where('type', '!=', 'sandbox')->select('categories.*')
            ->selectSub(Product::where('environment', $mode)->whereColumn('category_id', 'categories.id')->selectRaw('COUNT(*)'), 'total')
            ->orderBy('name')->get()];
    }

    private function categories()
    {
        return Category::where('type', '!=', 'sandbox')->orderBy('name')->get();
    }

    public static function brandNames(): array
    {
        return Product::where('environment', TradingMode::current())->whereNotNull('brand')
            ->distinct()->orderBy('brand')->pluck('brand')->all();
    }

    public function product(?Product $product = null): array
    {
        abort_if($product && $product->environment !== TradingMode::current(), 404);

        return [
            'product' => $product?->load(['category', 'price', 'sellers' => fn ($query) => $query->orderByRaw(SupplierRegistry::RANK_SQL)
                ->orderBy('priority')->orderBy('cost')->orderBy('id'), 'sellers.score']),
            'categories' => $this->categories(),
            'brandNames' => self::brandNames(),
            'rates' => $product ? H2hPricing::rule(H2hPricing::rules($product->environment), (string) $product->brand) : null,
            'sellerLogs' => $product ? DB::table('seller_order_logs as l')->join('users as u', 'u.id', '=', 'l.actor_id')
                ->where('l.product_id', $product->id)->orderByDesc('l.id')->limit(20)
                ->get(['l.id', 'l.supplier_product_id', 'l.before', 'l.after', 'l.created_at', 'u.name as actor']) : collect(),
        ];
    }

    public function reconcile(AdminReconciliationService $service, array $filters = []): array
    {
        $report = new FinancialReport($filters);
        $input = validator($filters, ['cost_page' => ['sometimes', 'integer', 'min:1', 'max:'.FinancialReport::MAX_PAGE]])->validate();

        return [
            'reportPeriod' => $report,
            'costQueue' => $report->queue((int) ($input['cost_page'] ?? 1))->withQueryString(),
            'wallets' => $service->discrepancies()->orderBy('u.id')->paginate(20, ['*'], 'wallet_page')->withQueryString(),
            'reports' => DB::table('reconciliations')->orderByDesc('day')->paginate(15)->withQueryString(),
        ];
    }

    public function inbox(): array
    {
        return [
            'messages' => DB::table('contact_messages')->latest('id')->paginate(10, ['*'], 'messages')->withQueryString(),
            'subscribers' => DB::table('newsletter_subscribers')->latest('id')->paginate(10, ['*'], 'subscribers')->withQueryString(),
            'reviews' => DB::table('testimonials')->latest('updated_at')->paginate(10, ['*'], 'reviews')->withQueryString(),
            'company' => DB::table('settings')->whereIn('key', array_keys(CompanyService::CONTACT_RULES))->pluck('value', 'key'),
        ];
    }

    public function audit(array $filters): array
    {
        return ['events' => DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
                ->where('a.action', 'like', "%$q%")->orWhere('u.name', 'like', "%$q%")->orWhereIn('a.action', AuditLabel::search($q))))
            ->when($filters['group'] ?? null, fn ($query, $group) => $query->where(function ($query) use ($group) {
                foreach (AuditLabel::GROUPS[$group][1] as $prefix) {
                    $query->orWhere('a.action', 'like', $prefix.'%');
                }
            }))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('a.created_at', '>=', Carbon::parse($from, 'Asia/Jakarta')->startOfDay()->utc()))
            ->when($filters['until'] ?? null, fn ($query, $until) => $query->where('a.created_at', '<', Carbon::parse($until, 'Asia/Jakarta')->startOfDay()->addDay()->utc()))
            ->select('a.*', 'u.name as actor')->orderByDesc('a.id')->paginate(25)->withQueryString()];
    }
}
