<?php

namespace App\Services;

use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Menarik SKU milik pemasok yang sudah diganti dari seluruh daftar produk. SKU hanya diarsipkan, jadi riwayat pesanan,
 * peta seller dan harganya tetap ada dan dapat dikembalikan.
 */
final class SupplierArchive
{
    public function run(string $supplier, bool $restore, bool $force): int
    {
        if (! isset(SupplierRegistry::LABELS[$supplier]) || in_array($supplier, CatalogSyncService::sources(), true)) {
            throw new H2hException('23', 'Pilih pemasok lama yang tidak lagi menjadi sumber katalog.');
        }
        $mode = TradingMode::guard();

        return DB::transaction(function () use ($supplier, $restore, $force, $mode) {
            $at = now()->startOfSecond();
            if ($restore) {
                $last = DB::table('audit_logs')->where('action', 'catalog.supplier_archived')->where('after->supplier', $supplier)->latest('id')->value('after');
                $at = json_decode((string) $last, true)['at'] ?? null;
                if ($at === null) {
                    throw new H2hException('23', 'Tidak ada arsip pemasok ini yang dapat dikembalikan.');
                }
            }
            $only = fn (Builder $query) => $query->select('product_id')->from('supplier_products')->where('supplier', $supplier);
            $others = fn (Builder $query) => $query->select('product_id')->from('supplier_products')->where('supplier', '!=', $supplier);
            $products = DB::table('products')->where('environment', $mode)->whereIn('id', $only)->whereNotIn('id', $others)
                // SKU yang diarsipkan admin sendiri tidak ikut kembali.
                ->when($restore, fn ($query) => $query->where('deleted_at', $at), fn ($query) => $query->whereNull('deleted_at'));
            if (! $force) {
                return $products->count();
            }
            $count = $products->update(['deleted_at' => $restore ? null : $at, 'updated_at' => now()]);
            AdminAudit::note(null, $restore ? 'catalog.supplier_restored' : 'catalog.supplier_archived', 'catalog', 0,
                ['supplier' => $supplier, 'products' => $count, 'at' => $restore ? $at : $at->toDateTimeString(), 'via' => 'cli']);

            return $count;
        }, 3);
    }
}
