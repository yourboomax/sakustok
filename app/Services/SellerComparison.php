<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SellerComparison
{
    public const OPTIONS = ['biaya' => 'Biaya terendah', 'cepat' => 'Tercepat', 'andal' => 'Paling andal'];

    public function catalog(array $filters)
    {
        return Product::where('environment', TradingMode::current())
            ->when(filled($filters['q'] ?? null), function ($query) use ($filters) {
                $term = $filters['q'];
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->whereRaw("(LOWER(sku) LIKE LOWER(?) ESCAPE '!' OR LOWER(name) LIKE LOWER(?) ESCAPE '!')", [$pattern, $pattern]);
            })
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->with('price')->withCount(['sellers' => fn ($q) => $q->where('supplier', '!=', 'sandbox')])
            ->orderBy('sku')->orderBy('id')->paginate(30)->withQueryString();
    }

    public function detail(int $id, string $strategy): array
    {
        $product = Product::where('environment', TradingMode::current())->with('price')->findOrFail($id);
        $sellers = $product->sellers()->where('supplier', '!=', 'sandbox')
            ->orderBy('priority')->orderBy('cost')->orderBy('id')
            ->select(['id', 'supplier', 'priority', 'cost', 'is_active', 'is_blocked', 'updated_at'])
            ->selectSub(DB::table('catalog_offers')->select('updated_at')
                ->where('environment', $product->environment)
                ->whereColumn('source', 'supplier_products.supplier')
                ->whereColumn('buyer_sku_code', 'supplier_products.buyer_sku_code')
                ->whereColumn('cost', 'supplier_products.cost')->where('available', true), 'confirmed_at')
            ->withCasts(['confirmed_at' => 'datetime'])->get();
        $end = now();
        $start = $end->copy()->subDays(30);
        $stats = $this->statistics($product, $start, $end);
        $price = $product->price?->price;
        $minimum = max(0, $product->price?->min_margin ?? 0);
        $rows = [];
        foreach ($sellers as $seller) {
            $sample = $stats->get($seller->id);
            $attempts = (int) ($sample->attempts ?? 0);
            $timed = (int) ($sample->timed ?? 0);
            $rate = $attempts ? 100 * $sample->wins / $attempts : null;
            $seconds = $timed ? round($sample->seconds, 3) : null;
            $margin = $price > 0 && $seller->cost > 0 ? $price - $seller->cost : null;
            $issues = array_filter([
                $product->status !== 'active' ? 'Produk tidak aktif' : null,
                ! $seller->is_active ? 'Seller nonaktif' : null,
                $seller->is_blocked ? 'Diblokir' : null,
                $seller->cost <= 0 ? 'Biaya tidak valid' : null,
                $price <= 0 ? 'Harga belum valid' : null,
                $margin !== null && $seller->cost > H2hPricing::ceiling($price, $minimum, $product->price?->markup_bps ?? 0) ? 'Margin kurang' : null,
            ]);
            $available = ! $issues;
            $updated = max($seller->confirmed_at, $seller->updated_at);
            if (! $updated || $updated < $end->copy()->subDay() || $updated > $end) {
                $issues[] = 'Pembaruan basi atau tidak valid';
            }
            if ($strategy === 'cepat' && $timed < 5) {
                $issues[] = 'Kurang dari 5 durasi sukses';
            }
            if ($strategy === 'andal' && $attempts < 5) {
                $issues[] = 'Kurang dari 5 upaya final';
            }
            $metric = match ($strategy) {
                'andal' => -$rate,
                'cepat' => $seconds,
                default => $seller->cost,
            };
            $key = [(bool) $issues, $metric, $seller->cost, $seller->priority, $seller->id];
            $rows[] = compact('seller', 'updated', 'attempts', 'timed', 'rate', 'seconds', 'margin', 'available', 'issues', 'key', 'sample');
        }
        usort($rows, fn ($a, $b) => $a['key'] <=> $b['key']);

        return compact('product', 'price', 'minimum', 'rows', 'strategy', 'start', 'end');
    }

    private function statistics(Product $product, $start, $end): Collection
    {
        $duration = match (DB::connection()->getDriverName()) {
            'sqlite' => '(julianday(t.finalized_at) - julianday(a.created_at)) * 86400',
            'pgsql' => 'EXTRACT(EPOCH FROM (t.finalized_at - a.created_at))',
            default => 'TIMESTAMPDIFF(SECOND, a.created_at, t.finalized_at)',
        };
        $valid = "a.result = 'success' AND t.finalized_at >= a.created_at AND t.finalized_at <= ?";

        return DB::table('transactions as t')
            ->join('transaction_attempts as a', 't.id', '=', 'a.transaction_id')
            ->where('t.product_id', $product->id)->where('t.sku', $product->sku)
            ->where('t.environment', $product->environment)->where('t.mode', 'production')
            ->whereBetween('a.created_at', [$start, $end])->whereIn('a.result', ['success', 'failed'])
            ->groupBy('a.supplier_product_id')
            ->selectRaw('a.supplier_product_id, COUNT(*) AS attempts, MAX(a.created_at) AS latest')
            ->selectRaw("SUM(CASE WHEN a.result = 'success' THEN 1 ELSE 0 END) AS wins")
            ->selectRaw("COUNT(CASE WHEN $valid THEN 1 END) AS timed, AVG(CASE WHEN $valid THEN $duration END) AS seconds", [$end, $end])
            ->get()->keyBy('supplier_product_id');
    }
}
