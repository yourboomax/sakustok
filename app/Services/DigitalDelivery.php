<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Models\User;
use App\Services\Suppliers\AttemptEvidence;
use App\Services\Suppliers\OmnisakuDriver;
use App\Services\Suppliers\SupplierEvidence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Data produk digital dibaca langsung dari Omnisaku setiap kali pemilik membukanya. SakuStok tidak
 * menyimpan salinannya, jadi data akun tidak ada di basis data, log, webhook, CSV atau panel admin.
 */
final class DigitalDelivery
{
    /** Dokumentasi dan Development selalu memakai data yang sama, terpisah dari akun pembeli. */
    public const SAMPLE = [['username' => 'reseller@example.com', 'password' => null, 'code' => 'DEV-001', 'notes' => null]];

    public function __construct(private OmnisakuDriver $driver) {}

    public static function available(Transaction $order): bool
    {
        return self::attempt($order) !== null;
    }

    /** Pesanan digital yang masih disiapkan penjualnya, supaya pembeli tidak mengira pesanannya bermasalah. */
    public static function preparing(Transaction $order): bool
    {
        return $order->status === 'pending' && AttemptEvidence::digital($order->attempts->sortBy('id')->last());
    }

    private static function attempt(Transaction $order): ?TransactionAttempt
    {
        if ($order->status !== 'success' || $order->mode !== 'production') {
            return null;
        }
        $attempt = $order->attempts->sortBy('id')->last(fn (TransactionAttempt $attempt) => $attempt->result === 'success');

        return AttemptEvidence::digital($attempt) ? $attempt : null;
    }

    /** @return list<array{username: ?string, password: ?string, code: ?string, notes: ?string}> */
    public function open(User $owner, Transaction $order, string $channel): array
    {
        if ($order->user_id !== $owner->id) {
            throw new H2hException('25', 'Transaksi tidak ditemukan.', 404);
        }
        if ($order->mode === 'sandbox' && $order->status === 'success') {
            return self::SAMPLE;
        }
        $attempt = self::attempt($order);
        // Referensi yang diubah di basis data tidak boleh membuka data milik pembeli lain.
        if (! $attempt || ! AttemptEvidence::validRequest($order, $attempt) || ! SupplierEvidence::intact($order->id)) {
            throw new H2hException('22', 'Pesanan ini tidak memiliki data produk digital yang siap dibuka.');
        }
        // Batas permintaan Omnisaku berlaku untuk seluruh server. Sisakan jatahnya untuk pesanan dan statusnya.
        foreach (['delivery:'.$owner->id => 20, 'delivery:all' => 60] as $key => $maximum) {
            if (RateLimiter::hit($key, 60) > $maximum) {
                throw new H2hException('29', 'Data produk terlalu sering dibuka. Coba lagi satu menit lagi.', 429);
            }
        }
        $accounts = $this->driver->accounts($attempt->request);
        if ($accounts === null) {
            throw new H2hException('22', 'Data produk belum dapat dibuka. Coba lagi beberapa saat lagi.', 503);
        }
        // Jejak pembukaan membantu menyelesaikan sengketa. Isinya tidak pernah ikut dicatat.
        DB::table('audit_logs')->insert([
            'actor_id' => $owner->id, 'action' => 'transaction.delivery_opened', 'subject_type' => 'transaction', 'subject_id' => $order->id,
            'after' => json_encode(['channel' => $channel, 'accounts' => count($accounts)], JSON_THROW_ON_ERROR),
            'ip' => request()->ip(), 'created_at' => now(),
        ]);

        return $accounts;
    }
}
