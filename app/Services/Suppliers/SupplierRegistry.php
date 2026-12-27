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

    /** Bila Digiflazz sumber utamanya, VIP hanya dipakai saat tidak ada seller Digiflazz yang layak. */
    public const RANK_SQL = "CASE WHEN supplier = 'vip' THEN 1 ELSE 0 END";

    /** Pemasok yang melayani seluruh katalog. Yang lain hanya pelengkapnya. */
    public static function primary(): string
    {
        return (string) config('h2h.driver');
    }

    /** Penjelasan urutan pemakaian untuk panel admin. */
    public static function order(): string
    {
        return self::primary() === self::OMNISAKU
            ? 'Semua pesanan baru dikirim ke Omnisaku. Pemasok lama hanya menyelesaikan pesanan yang sudah ada.'
            : 'Urutan terpilih: Digiflazz lebih dulu, kemudian prioritas terkecil dan modal terendah. VIP Payment hanya dipakai saat Digiflazz tidak tersedia atau gagal pasti.';
    }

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
        $closed = array_filter(self::TRACKED, fn (string $supplier) => ! self::enabled($supplier)
            || ($supplier !== $syncing && ! self::fresh($supplier)));

        return array_values(array_unique([...self::replaced(), ...$closed]));
    }

    /**
     * Pemasok yang produknya tidak ditampilkan. Katalog Omnisaku yang terlambat diperbarui menutup pesanan,
     * tetapi tidak mengosongkan halaman produk.
     *
     * @return list<string>
     */
    public static function hidden(): array
    {
        return self::replaced() ?: self::closed();
    }

    /** Semua produk berasal dari Omnisaku, jadi pemasok lama hanya menyelesaikan pesanan yang sudah ada. */
    private static function replaced(): array
    {
        return self::primary() === self::OMNISAKU ? ['digiflazz', self::VIP] : [];
    }

    public static function open(string $supplier): bool
    {
        return self::enabled($supplier) && self::fresh($supplier);
    }

    public static function fresh(string $supplier): bool
    {
        $runs = fn () => DB::table('catalog_syncs')->where('source', $supplier)->where('environment', TradingMode::current());

        // Pernyataan terakhir pemasok bahwa pesanannya ditutup berlaku langsung, walaupun katalognya masih segar.
        return $runs()->where('status', 'success')->where('created_at', '>', now()->subMinutes(self::FRESH_MINUTES))->exists()
            && (bool) ($runs()->whereNotNull('accepting')->latest('id')->value('accepting') ?? true);
    }

    /** Pemasok menolak pesanan karena jalurnya ditutup. Pesanan berikutnya ditahan sampai sinkronisasi menyatakan jalurnya terbuka. */
    public static function refuse(string $supplier): void
    {
        DB::table('catalog_syncs')->where('id', DB::table('catalog_syncs')->where('source', $supplier)
            ->where('environment', TradingMode::current())->max('id'))->update(['accepting' => false]);
    }

    /** Lewat 15 menit tanpa hasil. Berlaku untuk semua pemasok, termasuk produk digital yang dikirim manual. */
    public static function overdue(Builder $orders): Builder
    {
        return $orders->where('transactions.status', 'pending')->where('transactions.created_at', '<', now()->subMinutes(15));
    }

    /** Bagian dari overdue() berupa produk digital yang sudah diterima Omnisaku dan tinggal menunggu kiriman manualnya. */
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
            ->where('waiting.request->terms->type', 'digital')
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
