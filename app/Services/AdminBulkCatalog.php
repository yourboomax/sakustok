<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Markup dan status massal untuk SKU terpilih.
 *
 * Pratinjau dan penerapan memakai perhitungan yang sama (rows()) sehingga harga
 * yang dilihat admin persis sama dengan yang disimpan. Produk aktif tidak boleh
 * dijual di bawah modal seller termurah ditambah margin minimum.
 */
class AdminBulkCatalog
{
    public const PRICE_LIMIT = 10_000_000_000;

    /** Batas jumlah produk per aksi agar pratinjau dan transaksi tetap wajar. */
    public const MAX_SELECTION = 500;

    /**
     * Bangun pratinjau tanpa menyimpan apa pun.
     *
     * @return array{rows: Collection, changes: int, violations: int, blocked: int}
     */
    public function preview(User $actor, array $input): array
    {
        abort_unless($actor->isAdmin(), 403);

        return $this->result($this->rows($this->load($input['product_ids']), $input));
    }

    /**
     * Terapkan perubahan ke produk terpilih dalam satu transaksi.
     *
     * @return array{applied: int, rows: Collection}
     */
    public function apply(User $actor, array $input): array
    {
        abort_unless($actor->isAdmin(), 403);

        return DB::transaction(function () use ($actor, $input) {
            AdminAudit::authorize($actor);
            $products = $this->load($input['product_ids'], lock: true);
            $rows = $this->rows($products, $input);
            $violations = $rows->where('violation', true);
            if ($violations->isNotEmpty()) {
                $message = $violations->where('price_invalid', true)->isNotEmpty()
                    ? 'Harga hasil markup harus antara Rp1 dan Rp10.000.000.000.'
                    : $violations->count().' produk akan dijual di bawah modal seller ditambah margin minimum. Perbaiki harga atau nonaktifkan produk itu.';
                throw new H2hException('22', $message);
            }
            $blocked = $rows->where('blocked', true);
            if ($blocked->isNotEmpty()) {
                throw new H2hException('22', $blocked->count().' produk belum bisa diaktifkan. Periksa kategori dan seller aktif.');
            }
            $applied = 0;
            foreach ($rows as $row) {
                $product = $row['product'];
                $priceChanged = $row['new_price'] !== $row['old_price'];
                $statusChanged = $row['new_status'] !== $row['old_status'] || $row['cancel_resume'];
                if (! $priceChanged && ! $statusChanged) {
                    continue;
                }
                if ($priceChanged) {
                    $product->price()->updateOrCreate(['tier' => 'public'], [
                        'price' => $row['new_price'], 'min_margin' => $row['min_margin'],
                        'special_price' => null, 'special_bps' => 0,
                    ]);
                }
                if ($statusChanged) {
                    $product->update(['status' => $row['new_status'], 'resume_on_sync' => false]);
                }
                AdminAudit::record($actor, 'product.bulk_updated', 'product', $product->id,
                    ['price' => $row['old_price'], 'status' => $row['old_status'], 'resume_on_sync' => $row['old_resume']],
                    ['price' => $row['new_price'], 'status' => $row['new_status'], 'resume_on_sync' => $product->resume_on_sync,
                        'markup_type' => $input['markup_type'] ?? null, 'markup_value' => $input['markup_value'] ?? null]);
                $applied++;
            }

            return ['applied' => $applied, 'rows' => $rows];
        }, 3);
    }

    private function load(array $ids, bool $lock = false): Collection
    {
        $query = Product::with(['price', 'sellers' => fn ($query) => $query->available()])
            ->where('environment', TradingMode::guard())
            ->whereKey(array_map('intval', $ids))
            ->orderBy('sku');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /** Modal seller termurah yang benar-benar bisa dipakai (bukan sandbox). */
    private function lowestCost(Product $product): ?int
    {
        return $product->sellers->where('supplier', '!=', 'sandbox')->min('cost');
    }

    private function newPrice(Product $product, array $input): int
    {
        $old = (int) ($product->price?->price ?? 0);
        if (($input['markup_type'] ?? null) === null) {
            return $old;
        }
        $value = (int) $input['markup_value'];
        if ($input['markup_type'] === 'percent') {
            // Persen positif dibulatkan ke atas agar tidak diam-diam memotong margin;
            // persen negatif dibulatkan ke arah nol agar penurunan harga tidak berlebihan.
            $change = $value >= 0 ? intdiv($old * $value + 99, 100) : -intdiv($old * -$value, 100);
        } else {
            $change = $value;
        }

        return $old + $change;
    }

    private function rows(Collection $products, array $input): Collection
    {
        return $products->map(function (Product $product) use ($input) {
            $oldPrice = (int) ($product->price?->price ?? 0);
            $margin = max(0, (int) ($product->price?->min_margin ?? 0));
            $newPrice = $this->newPrice($product, $input);
            $status = $input['status'] ?? null;
            $newStatus = $status ?? $product->status;
            $cost = $this->lowestCost($product);
            $floor = $cost === null ? null : H2hPricing::price($cost, $margin, $product->price?->markup_bps ?? 0);
            $priceChanged = $newPrice !== $oldPrice;
            $activating = $newStatus === 'active' && $product->status !== 'active';
            // Harga yang akan disimpan harus tetap dalam batas yang diterima form produk biasa.
            $priceInvalid = $priceChanged && ($newPrice < 1 || $newPrice > self::PRICE_LIMIT);
            $violation = $priceInvalid
                || ($newStatus === 'active' && $floor !== null && $newPrice < $floor);
            $blocked = $activating && ($cost === null || $product->category_id === null);

            return [
                'product' => $product,
                'sku' => $product->sku,
                'name' => $product->name,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'min_margin' => $margin,
                'floor' => $floor,
                'old_status' => $product->status,
                'new_status' => $newStatus,
                'old_resume' => $product->resume_on_sync,
                'cancel_resume' => $status !== null && $product->resume_on_sync,
                'violation' => $violation,
                'price_invalid' => $priceInvalid,
                'blocked' => $blocked,
            ];
        })->values();
    }

    private function result(Collection $rows): array
    {
        return [
            'rows' => $rows,
            'changes' => $rows->filter(fn ($row) => $row['new_price'] !== $row['old_price']
                || $row['new_status'] !== $row['old_status'] || $row['cancel_resume'])->count(),
            'violations' => $rows->where('violation', true)->count(),
            'blocked' => $rows->where('blocked', true)->count(),
        ];
    }
}
