<?php

namespace App\Services\Suppliers;

use App\Services\TradingMode;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Satu tempat untuk urutan, kesiapan dan driver pemasok. Katalog, harga, pembelian dan worker
 * memakai aturan yang sama, sehingga SKU yang tampil siap jual memang dapat diproses.
 */
final class SupplierRegistry
{
    public const VIP = 'vip';

    public const OMNISAKU = 'omnisaku';

    /** Tanpa callback ke SakuStok. Upaya yang mungkin terkirim hanya dibaca statusnya. */
    public const TRACKED = [self::VIP, self::OMNISAKU];

    public const LABELS = [
        'digiflazz' => 'Digiflazz', 'mock' => 'Pengembangan', self::VIP => 'VIP Payment', self::OMNISAKU => 'Omnisaku',
    ];

    /** Pemasok ini tidak menerima batas harga, jadi modal lama tidak boleh dipakai untuk pesanan baru. */
    public const FRESH_MINUTES = 45;

    /** Digiflazz selalu didahulukan. VIP hanya dipakai saat tidak ada seller Digiflazz yang layak. */
    public const RANK_SQL = "CASE WHEN supplier = 'vip' THEN 1 ELSE 0 END";

    public static function rank(string $supplier): int
    {
        return $supplier === self::VIP ? 1 : 0;
    }

    public static function driver(string $supplier): SupplierDriver
    {
        return match ($supplier) {
            'sandbox' => app(MockDriver::class),
            self::VIP => app(VipDriver::class),
            self::OMNISAKU => app(OmnisakuDriver::class),
            default => app(SupplierDriver::class),
        };
    }

    /** Saklar dan kredensial saja. Pesanan lama tetap dapat diperiksa saat saklar dimatikan. */
    public static function enabled(string $supplier): bool
    {
        return match ($supplier) {
            self::VIP => VipDriver::enabled(),
            self::OMNISAKU => OmnisakuDriver::enabled(),
            default => true,
        };
    }

    /**
     * Pemasok yang tidak boleh menerima pesanan baru.
     *
     * @param  ?string  $syncing  sumber yang katalognya sedang diperbarui, jadi modalnya pasti baru
     * @return list<string>
     */
    public static function closed(?string $syncing = null): array
    {
        return array_values(array_filter(self::TRACKED, fn (string $supplier) => ! self::enabled($supplier)
            || ($supplier !== $syncing && ! self::fresh($supplier))));
    }

    public static function fresh(string $supplier): bool
    {
        $runs = DB::table('catalog_syncs')->where('source', $supplier)->where('environment', TradingMode::current())
            ->where('created_at', '>', now()->subMinutes(self::FRESH_MINUTES));
        // Owner Omnisaku dapat menutup jalurnya kapan saja. Satu sinkronisasi gagal langsung menghentikan
        // pesanan baru, supaya saldo member tidak tertahan menunggu jalur yang sudah ditutup.
        if ($supplier === self::OMNISAKU) {
            return $runs->where('status', '!=', 'running')->latest('id')->value('status') === 'success';
        }

        return $runs->where('status', 'success')->exists();
    }

    /** Lewat 15 menit tanpa hasil. Berlaku untuk semua pemasok, termasuk produk digital yang dikirim manual. */
    public static function overdue(Builder $orders): Builder
    {
        return $orders->where('transactions.status', 'pending')->where('transactions.created_at', '<', now()->subMinutes(15));
    }

    /** Bagian dari overdue() yang sudah diterima Omnisaku dan tinggal menunggu kiriman manualnya. */
    public static function awaiting(Builder $orders): Builder
    {
        return self::overdue($orders)->whereNull('transactions.conflict_at')->whereExists(self::accepted(...));
    }

    /**
     * Untuk status layanan publik. Kiriman manual yang sudah diterima tetap ditandai di panel admin,
     * tetapi bukan gangguan bagi pembeli pulsa atau game.
     */
    public static function exceptAwaiting(Builder $orders): Builder
    {
        return $orders->where(fn ($query) => $query->whereNotNull('transactions.conflict_at')->orWhereNotExists(self::accepted(...)));
    }

    private static function accepted(Builder $attempt): void
    {
        $attempt->from('transaction_attempts as waiting')->join('supplier_products as source', 'source.id', '=', 'waiting.supplier_product_id')
            ->whereColumn('waiting.transaction_id', 'transactions.id')->where('source.supplier', self::OMNISAKU)
            ->where('waiting.result', 'pending')->where('waiting.trust', SupplierEvidence::VERIFIED)->where('waiting.raw_response->rc', '03');
    }

    /** Mengikat upaya ke akun pemasok tanpa menyimpan identitas akunnya. */
    public static function account(string $supplier): string
    {
        return hash('sha256', $supplier.'|'.match ($supplier) {
            self::VIP => (string) config('partners.vip.id'),
            // Kunci boleh diganti di tengah pesanan. Yang tidak boleh tertukar adalah uji dan nyata.
            self::OMNISAKU => (string) config('partners.omnisaku.mode'),
        });
    }
}
