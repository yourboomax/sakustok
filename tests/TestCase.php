<?php

namespace Tests;

use App\Models\Deposit;
use App\Services\TradingMode;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /**
     * Aktifkan deposit secara eksplisit seperti yang dilakukan admin, untuk tes alur deposit.
     * Tanpa ini deposit tetap mati (bawaan aman), meskipun mode dan kredensial sudah siap.
     */
    protected function activateDeposits(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'deposits_activation'], ['value' => 'on']);
    }

    /** Buat tagihan deposit langsung di basis data tanpa alur aktivasi. */
    protected function makeDeposit(array $attributes): Deposit
    {
        return Deposit::create(array_merge([
            'environment' => TradingMode::guard(), 'method' => 'QRIS', 'amount' => 50000,
            'fee' => 0, 'status' => 'unpaid', 'expired_at' => now()->addHour(),
        ], $attributes));
    }

    /** Jumlah produk yang tampil di katalog publik untuk satu layanan (brand). */
    protected function publicCatalogTotal(string $brand): int
    {
        $catalog = $this->get('/produk')->assertOk()->viewData('catalog');

        return (int) collect($catalog)->flatten(1)->firstWhere('brand', $brand)?->total;
    }
}
