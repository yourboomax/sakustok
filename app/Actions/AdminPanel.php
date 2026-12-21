<?php

namespace App\Actions;

use App\Models\BalanceMutation;
use App\Models\Category;
use App\Models\Deposit;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminBulkCatalog;
use App\Services\AdminOperations;
use App\Services\AdminReconciliationService;
use App\Services\AdminWebhookHistory;
use App\Services\TradingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class AdminPanel
{
    public function dashboard(): array
    {
        $mode = TradingMode::current();
        $orders = Transaction::where('environment', $mode)->where('mode', 'production');
        $local = now('Asia/Jakarta');
        $today = $local->copy()->startOfDay()->utc();
        $cutoff = $local->copy()->subMinutes(15)->utc();
        $stale = (clone $orders)->where('status', 'pending')->where('created_at', '<', $cutoff);
        $snapshot = json_decode(DB::table('settings')->where('key', 'supplier_balance')->value('value') ?? 'null', true);

        // Hari ini bagian dari bulan berjalan. Hitung keempat KPI dalam satu pembacaan.
        $money = (clone $orders)->where('status', 'success')
            ->where('created_at', '>=', $local->copy()->startOfMonth()->utc())
            ->selectRaw('SUM(price) AS revenue_month, SUM(cost) AS cost_month')
            ->selectRaw('SUM(CASE WHEN created_at >= ? THEN price ELSE 0 END) AS revenue_today', [$today])
            ->selectRaw('SUM(CASE WHEN created_at >= ? THEN cost ELSE 0 END) AS cost_today', [$today])
            ->first();

        return [
            'counts' => (clone $orders)->where('created_at', '>=', $today)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
            'revenue' => ['today' => (int) $money->revenue_today, 'month' => (int) $money->revenue_month],
            'cost' => ['today' => (int) $money->cost_today, 'month' => (int) $money->cost_month],
            'stale' => $stale->count(),
            'openAlerts' => DB::table('fraud_alerts')->whereIn('state', ['open', 'investigating'])->count(),
            'lastScan' => \App\Services\ServiceReadiness::lastScan(),
            'balance' => TradingMode::ordersEnabled() && ($snapshot['environment'] ?? null) === $mode ? $snapshot : null,
            'members' => User::where('role', 'member')->count(),
            'deposits' => Deposit::where('environment', $mode)->where('needs_review', true)->count(),
            'orders' => $orders->with('user')->where(fn ($q) => $q->where('needs_review', true)
                ->orWhere(fn ($q) => $q->where('status', 'pending')->where('created_at', '<', $cutoff)))
                ->oldest('id')->limit(10)->get(),
        ];
    }

    public function announcements(): array
    {
        return ['announcements' => \App\Models\Announcement::with('author:id,name')->latest('id')->paginate(20),
            'levels' => \App\Models\Announcement::LEVELS];
    }

    public function members(array $filters): array
    {
        return ['members' => User::with('balance')->where('role', 'member')
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%$q%")->orWhere('email', 'like', "%$q%")))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->paginate(20)->withQueryString()];
    }

    public function member(User $member): array
    {
        abort_unless($member->role === 'member', 404);

        return [
            'member' => $member->load('balance'),
            'mutations' => BalanceMutation::where('user_id', $member->id)->latest('id')->paginate(15),
            'orders' => Transaction::with('user')->where('user_id', $member->id)->latest('id')->limit(10)->get(),
            'deposits' => Deposit::where('user_id', $member->id)->latest('id')->limit(10)->get(),
        ];
    }

    public function orders(array $filters): array
    {
        $query = Transaction::with('user')->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
            ->where('ref_id', 'like', "%$q%")->orWhere('trx_id', 'like', "%$q%")->orWhere('destination', $q)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['mode'] ?? null, fn ($query, $mode) => $query->where('mode', $mode))
            ->when($filters['today'] ?? null, fn ($query) => $query->where('created_at', '>=', now('Asia/Jakarta')->startOfDay()->utc())
                ->where('created_at', '<', now('Asia/Jakarta')->addDay()->startOfDay()->utc()))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse($from, 'Asia/Jakarta')->startOfDay()->utc()))
            ->when($filters['until'] ?? null, fn ($query, $until) => $query->where('created_at', '<', \Illuminate\Support\Carbon::parse($until, 'Asia/Jakarta')->startOfDay()->addDay()->utc()))
            ->when($filters['review'] ?? null, fn ($query) => $query->where('needs_review', true))
            ->when($filters['stale'] ?? null, fn ($query) => $query->where('status', 'pending')->where('created_at', '<', now()->subMinutes(15)));

        return ['orders' => $query->latest('id')->paginate(20)->withQueryString()];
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

    public function deposits(array $filters): array
    {
        return ['deposits' => $this->depositQuery($filters)->latest('id')->paginate(20)->withQueryString()];
    }

    private function depositQuery(array $filters): Builder
    {
        $reference = $filters['q'] ?? null;

        return Deposit::with('user:id,name,email')
            ->select([
                'id', 'user_id', 'merchant_ref', 'gateway_ref', 'method', 'amount', 'fee',
                'status', 'needs_review', 'created_at', 'expired_at', 'paid_at',
            ])
            ->when(filled($reference), fn ($query) => $query->where(fn ($query) => $query
                ->where('merchant_ref', 'like', "%$reference%")->orWhere('gateway_ref', $reference)))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['review'] ?? null, fn ($query) => $query->where('needs_review', true))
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
        ]);
    }

    public function products(array $filters): array
    {
        return [
            'products' => $this->productQuery($filters)->orderBy('sku')->paginate(20)->withQueryString(),
            'categories' => $this->categories(),
        ];
    }

    public function bulkProducts(array $filters): array
    {
        // Daftar penuh hasil filter (dibatasi) agar "pilih semua" berlaku untuk seluruh hasil, bukan satu halaman.
        return [
            'products' => $this->productQuery($filters)->orderBy('sku')->limit(AdminBulkCatalog::MAX_SELECTION + 1)->get(),
            'categories' => $this->categories(),
        ];
    }

    private function productQuery(array $filters): \Illuminate\Database\Eloquent\Builder
    {
        return Product::with(['category', 'price', 'sellers'])->where('environment', TradingMode::current())
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
                ->where('sku', 'like', "%$q%")->orWhere('name', 'like', "%$q%")->orWhere('brand', 'like', "%$q%")))
            ->when($filters['status'] ?? null, fn ($query, $status) => $status === 'archived'
                ? $query->onlyTrashed() : $query->where('status', $status))
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->where('category_id', (int) $category));
    }

    private function categories()
    {
        return Category::where('type', '!=', 'sandbox')->orderBy('name')->get();
    }

    public function product(?Product $product = null): array
    {
        abort_if($product && $product->environment !== TradingMode::current(), 404);

        return [
            'product' => $product?->load(['price', 'sellers' => fn ($query) => $query->orderBy('priority')->orderBy('cost'),
                'sellers.score']),
            'categories' => $this->categories(), 'margin' => app(AdminOperations::class)->settings()['default_margin'],
            'sellerLogs' => $product ? DB::table('seller_order_logs as l')->join('users as u', 'u.id', '=', 'l.actor_id')
                ->where('l.product_id', $product->id)->orderByDesc('l.id')->limit(20)
                ->get(['l.id', 'l.supplier_product_id', 'l.before', 'l.after', 'l.created_at', 'u.name as actor']) : collect(),
        ];
    }

    public function reconcile(AdminReconciliationService $service): array
    {
        return [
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
            'company' => DB::table('settings')->whereIn('key', ['address', 'hotline', 'support_email'])->pluck('value', 'key'),
        ];
    }

    public function audit(array $filters): array
    {
        return ['events' => DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->where(fn ($query) => $query
                ->where('a.action', 'like', "%$q%")->orWhere('u.name', 'like', "%$q%")))
            ->select('a.*', 'u.name as actor')->orderByDesc('a.id')->paginate(25)->withQueryString()];
    }
}
