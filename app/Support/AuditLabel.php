<?php

namespace App\Support;

use App\Services\H2hPricing;
use Illuminate\Support\Str;

/** Nama tindakan di log audit untuk dibaca admin. Kode aslinya tetap ditampilkan dan tidak pernah diubah. */
final class AuditLabel
{
    /** @var array<string, array{string, list<string>}> */
    public const GROUPS = [
        'produk' => ['Produk, harga, dan katalog', ['product.', 'pricing.', 'category.', 'seller.', 'catalog.', 'supplier.']],
        'transaksi' => ['Transaksi dan webhook', ['transaction.', 'webhook.', 'evidence.']],
        'uang' => ['Deposit, saldo, dan rekonsiliasi', ['deposit.', 'balance.', 'member_transfer.', 'reconciliation.']],
        'member' => ['Member dan tiket', ['member.', 'level.', 'network.', 'ticket.', 'company.', 'announcement.']],
        'keamanan' => ['Akun admin dan keamanan', ['admin.', 'account.', 'security.', 'approval.', 'fraud.', 'monitor.', 'api_credential.']],
        'sistem' => ['Pengaturan', ['settings.', 'log_retention.']],
    ];

    private const ACTIONS = [
        'account.admin_credentials_revoked' => 'Kunci API akun admin dicabut', 'account.deleted' => 'Akun dihapus',
        'account.two_factor_enabled' => '2FA diaktifkan', 'account.two_factor_disabled' => '2FA dimatikan', 'account.two_factor_reset' => '2FA diatur ulang',
        'admin.invitation.password_login' => 'Login dengan sandi diizinkan untuk undangan admin',
        'admin.invitation.issued' => 'Kode aktivasi admin diterbitkan', 'admin.invitation.migrated' => 'Undangan lama diberi kode aktivasi',
        'admin.invitation.approved' => 'Undangan admin disetujui', 'admin.invitation.failed' => 'Pengiriman kode aktivasi admin gagal',
        'admin.invitation.notifying' => 'Pengiriman pemberitahuan undangan dimulai', 'admin.invitation.notified' => 'Pemberitahuan undangan dikirim',
        'admin.invitation.notify_failed' => 'Pengiriman pemberitahuan undangan belum terkonfirmasi', 'admin.invitation.activation_sent' => 'Kode aktivasi admin dikirim',
        'admin.invitation.requested' => 'Undangan admin dibuat', 'admin.invitation.revoked' => 'Undangan admin dibatalkan',
        'admin.mail.updated' => 'Pilihan email admin diubah', 'admin.provisioned' => 'Admin baru aktif', 'announcement.saved' => 'Pengumuman disimpan',
        'api_credential.issued' => 'Kunci API dibuat', 'api_credential.revoked' => 'Kunci API dicabut', 'api_credential.settings_updated' => 'Pengaturan API diubah',
        'approval.approved' => 'Pengajuan disetujui', 'approval.proposed' => 'Pengajuan dibuat', 'approval.rejected' => 'Pengajuan ditolak',
        'balance.adjusted' => 'Saldo member dikoreksi', 'catalog.failed' => 'Sinkronisasi katalog gagal', 'catalog.import_batch' => 'Sebagian produk diimpor',
        'catalog.imported' => 'Produk ditambahkan dari katalog', 'catalog.imported_all' => 'Impor produk selesai', 'catalog.supplier_archived' => 'SKU pemasok lama diarsipkan',
        'catalog.supplier_restored' => 'SKU pemasok lama dipulihkan', 'catalog.sync_started' => 'Sinkronisasi katalog dimulai', 'catalog.synced' => 'Katalog disinkronkan',
        'category.saved' => 'Kategori disimpan', 'company.updated' => 'Kontak perusahaan diubah', 'company.publish' => 'Ulasan ditayangkan', 'company.hide' => 'Ulasan disembunyikan',
        'company.handled' => 'Pesan kontak ditandai selesai', 'company.unsubscribe' => 'Langganan kabar dihapus',
        'deposit.activated' => 'Deposit dinyalakan', 'deposit.deactivated' => 'Deposit dimatikan', 'deposit.binance.settings' => 'Pengaturan Binance Pay diubah',
        'deposit.exported' => 'Data deposit diunduh', 'deposit.flag' => 'Deposit ditandai untuk ditinjau', 'deposit.methods.updated' => 'Metode deposit diubah', 'deposit.tariff.updated' => 'Tarif deposit diubah',
        'evidence.viewed' => 'Bukti pemasok dibuka', 'fraud.reviewed' => 'Kasus anti-fraud ditinjau', 'level.admin_restored' => 'Level Spesial dipulihkan',
        'level.manual_revoked' => 'Level Spesial dicabut karena pembelian web', 'log_retention.updated' => 'Retensi log diubah',
        'member.activate' => 'Akun member diaktifkan', 'member.created' => 'Member dibuat', 'member.freeze' => 'Akun member dibekukan', 'member.premium_changed' => 'Izin Premium diubah',
        'member.unfreeze' => 'Akun member diaktifkan', 'member.updated' => 'Data member diubah', 'monitor.scan' => 'Pemindaian anti-fraud', 'monitor.scan_batch' => 'Pemindaian anti-fraud sebagian',
        'network.joined' => 'Member bergabung sebagai downline', 'network.left' => 'Member keluar dari downline',
        'pricing.applied' => 'Harga diperbarui sesuai margin', 'pricing.brand_removed' => 'Margin khusus merek dihapus', 'pricing.brand_updated' => 'Margin diubah',
        'product.archived' => 'Produk diarsipkan', 'product.bulk_updated' => 'Produk diubah massal', 'product.category_held' => 'Produk ditahan untuk kurasi',
        'product.transfer_classified' => 'Pulsa transfer dipisahkan dari pulsa reguler',
        'product.restored' => 'Produk dipulihkan', 'product.saved' => 'Produk disimpan', 'reconciliation.reported' => 'Nominal rekonsiliasi dicatat', 'security.pin_changed' => 'PIN keamanan diubah',
        'seller.package_changed' => 'Kode pemasok berganti paket', 'seller.priority.restored' => 'Prioritas seller dipulihkan', 'seller.saved' => 'Seller disimpan',
        'settings.updated' => 'Pengaturan situs diubah', 'supplier.balance' => 'Saldo pemasok diperiksa', 'ticket.closed' => 'Tiket ditutup', 'ticket.replied' => 'Tiket dibalas',
        'transaction.callback_held' => 'Callback pesanan ditahan', 'transaction.conflict' => 'Status pesanan bertentangan', 'transaction.delivery_opened' => 'Data produk digital dibuka',
        'transaction.excess_cost_reconciled' => 'Kelebihan modal dicocokkan', 'transaction.expired' => 'Pesanan kedaluwarsa', 'transaction.exported' => 'Data transaksi diunduh', 'transaction.flag' => 'Pesanan ditandai untuk ditinjau',
        'transaction.partial_refund_held' => 'Pengembalian sebagian ditahan', 'transaction.partial_refunded' => 'Pengembalian sebagian dicatat', 'transaction.recovery_denied' => 'Pemulihan pesanan ditolak',
        'transaction.refund' => 'Pesanan dikembalikan', 'transaction.refund_blocked' => 'Pengembalian dana ditahan', 'transaction.resolve' => 'Tinjauan pesanan ditutup', 'transaction.review_required' => 'Pesanan perlu ditinjau',
        'transaction.serial_received' => 'Nomor seri diterima', 'transaction.unsent_recovered' => 'Pesanan yang belum terkirim dipulihkan', 'webhook.admin_resend' => 'Webhook dikirim ulang admin',
        'webhook.manual_resend' => 'Webhook dikirim ulang member', 'webhook.sender_recovered' => 'Pengirim webhook dipulihkan',
    ];

    private const FIELDS = [
        'actor_id' => 'Pelaku', 'after' => 'Sesudah', 'amount' => 'Nominal', 'basic_bps' => 'Basic', 'before' => 'Sebelum', 'brand' => 'Merek', 'category_id' => 'ID kategori', 'changed' => 'Harga berubah',
        'cost' => 'Modal', 'created' => 'Produk baru', 'deleted_at' => 'Diarsipkan', 'description' => 'Deskripsi', 'email' => 'Email', 'environment' => 'Lingkungan', 'groups' => 'Jenis email', 'is_active' => 'Aktif', 'is_blocked' => 'Diblokir',
        'locked' => 'Harga dikunci', 'mapped' => 'Terpetakan', 'min_deposit' => 'Minimal deposit', 'min_margin' => 'Tambahan rupiah', 'name' => 'Nama', 'needs_review' => 'Perlu tinjauan', 'needs_zone' => 'Perlu zona', 'notes' => 'Catatan', 'outcome' => 'Hasil',
        'price' => 'Harga', 'priority' => 'Prioritas', 'process_estimate' => 'Estimasi proses', 'product_status' => 'Status produk', 'reason' => 'Alasan', 'searched' => 'Memakai pencarian', 'received' => 'Diterima', 'recipient_id' => 'Penerima', 'repriced' => 'Harga berubah', 'resume_on_sync' => 'Aktif saat stok kembali',
        'seller_name' => 'Nama seller', 'sku' => 'SKU', 'source' => 'Sumber', 'special_bps' => 'Spesial', 'special_price' => 'Harga Spesial', 'status' => 'Status', 'type' => 'Jenis', 'unavailable' => 'Tidak tersedia', 'whatsapp' => 'WhatsApp',
    ];

    private const VALUES = [
        'success' => 'Berhasil', 'pending' => 'Diproses', 'failed' => 'Gagal', 'active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan', 'frozen' => 'Dibekukan', 'paid' => 'Lunas', 'unpaid' => 'Belum dibayar', 'expired' => 'Kedaluwarsa',
        'production' => 'Produksi', 'sandbox' => 'Development', 'panel' => 'Web', 'api' => 'API', 'held' => 'Ditahan', 'cancelled' => 'Dibatalkan', 'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'open' => 'Baru', 'answered' => 'Dijawab', 'closed' => 'Selesai',
        'investigating' => 'Diperiksa', 'resolved' => 'Selesai', 'dismissed' => 'Bukan fraud', 'critical' => 'Tinggi', 'warning' => 'Waspada', 'deposit' => 'Deposit', 'purchase' => 'Pembelian', 'refund' => 'Pengembalian', 'partial_refund' => 'Pengembalian sebagian', 'adjustment' => 'Koreksi', 'transfer' => 'Transfer', 'voucher' => 'Voucher',
    ];

    public static function field(string $field): string
    {
        return self::FIELDS[$field] ?? $field;
    }

    /** Istilah status yang tersimpan dalam bahasa Inggris. Nilai lain dikembalikan apa adanya. */
    public static function term(string $value): string
    {
        return self::VALUES[$value] ?? $value;
    }

    public static function action(string $action): string
    {
        return self::ACTIONS[$action] ?? Str::of($action)->replace(['.', '_'], ' ')->ucfirst()->toString();
    }

    /** @return list<string> kode tindakan yang namanya memuat kata yang dicari */
    public static function search(string $words): array
    {
        return array_keys(array_filter(self::ACTIONS, fn (string $label) => mb_stripos($label, $words) !== false));
    }

    /**
     * Pasangan nilai sebelum dan sesudah. Bila keduanya ada, hanya kolom yang berubah yang ditampilkan.
     *
     * @return array<string, array{?string, ?string}>
     */
    public static function changes(?string $before, ?string $after): array
    {
        $old = json_decode($before ?? 'null', true);
        $new = json_decode($after ?? 'null', true);
        $old = is_array($old) ? $old : [];
        $new = is_array($new) ? $new : [];
        $rows = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            $was = self::value((string) $key, $old[$key] ?? null);
            $is = self::value((string) $key, $new[$key] ?? null);
            // Tarif yang dihapus tidak ada di nilai sesudah. Merek tetap penting walaupun namanya sama.
            $rate = in_array($key, ['basic_bps', 'special_bps'], true);
            if ($key === 'brand' && $is !== null && $was === $is) {
                $rows[$key] = [null, $is];

                continue;
            }
            // Catatan lama menyimpan seluruh baris sebelum perubahan, tetapi hanya kolom yang dikirim sesudahnya.
            if ($was === $is || (! $rate && $old && $new && ! array_key_exists($key, $new))) {
                continue;
            }
            $rows[(string) $key] = [$was, $is];
        }

        return $rows;
    }

    private static function value(string $field, mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            in_array($field, ['basic_bps', 'special_bps', 'markup_bps'], true) && is_int($value) => H2hPricing::label($value),
            $field === 'brand' && $value === H2hPricing::ALL => 'Semua produk',
            in_array($field, ['locked', 'needs_zone', 'needs_review', 'is_active', 'is_blocked', 'resume_on_sync'], true) && is_scalar($value) => $value ? 'Ya' : 'Tidak',
            in_array($field, ['status', 'product_status'], true) && is_string($value) => self::term($value),
            is_bool($value) => $value ? 'Ya' : 'Tidak',
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };
    }
}
