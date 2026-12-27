<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\CatalogSyncService;
use App\Services\H2hException;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\MockDriver;
use App\Services\Suppliers\SharedCatalog;
use App\Services\TradingMode;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SharedDigiflazzAccountTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->file = tempnam(sys_get_temp_dir(), 'sks-shared-');
        $this->beforeApplicationDestroyed(fn () => is_file($this->file) && unlink($this->file));
        config([
            'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.catalog_driver' => 'digiflazz',
            'h2h.shared_account' => true, 'h2h.shared_catalog' => $this->file,
            'h2h.username' => 'sample-account', 'h2h.key' => 'sample-shared-key', 'h2h.catalog_key' => null,
            'h2h.callback_secret' => 'sample-secret', 'app.url' => 'https://h2h.example.test',
        ]);
    }

    private function publish(int $age = 0): string
    {
        $rows = (new MockDriver)->pricelist();
        $rows[0]['tele'] = 'should-be-filtered';
        $data = SharedCatalog::encode(['fetched_at_ms' => now()->subMinutes($age)->getTimestampMs(), 'rows' => $rows],
            'sample-account', 'sample-shared-key');
        file_put_contents($this->file, $data);

        return $data;
    }

    public function test_shared_catalog_is_private_fresh_and_signed_and_does_not_pull_the_supplier_again(): void
    {
        $this->assertFalse(TradingMode::ordersEnabled());
        $payload = $this->publish();
        $this->assertStringNotContainsString('sample-shared-key', $payload);
        $this->assertStringNotContainsString('should-be-filtered', $payload);
        $this->assertSame(6, app(CatalogSyncService::class)->run()['received']);
        $this->assertTrue(TradingMode::ordersEnabled());
        $this->assertFalse(SharedCatalog::syncDue());
        $this->artisan('h2h:import-all', ['--margin' => '0'])->assertSuccessful();
        $item = Product::where('sku', 'DEMO-ML86')->firstOrFail();
        $this->assertSame(19570, $item->price->price);
        $this->assertSame(19380, $item->price->special_price);
        file_put_contents($this->file, str_replace('19000', '12000', $payload));
        $this->artisan('h2h:sync')->assertFailed();
        $this->assertSame(19000, $item->sellers()->firstOrFail()->cost);
        $this->publish(3);
        $this->artisan('h2h:sync')->assertFailed();
        $this->publish(16);
        $this->artisan('h2h:sync')->assertFailed();
        $this->publish();
        config(['h2h.username' => 'other-account']);
        $this->assertFalse(TradingMode::ordersEnabled());
        $this->artisan('h2h:sync')->assertFailed();
        config(['h2h.username' => 'sample-account']);
        $this->travel(16)->minutes();
        $this->assertFalse(TradingMode::ordersEnabled());
        $this->assertTrue(TradingMode::transportReady());
        $this->assertTrue(SharedCatalog::syncDue());
        Http::assertNothingSent();
    }

    public function test_shared_transactions_use_own_reference_callback_and_cost_with_the_same_buyer(): void
    {
        $this->publish();
        app(CatalogSyncService::class)->run();
        $this->artisan('h2h:import-all', ['--margin' => '0'])->assertSuccessful();
        $user = User::factory()->create();
        app(WalletService::class)->creditDeposit($user->id, 1, 30000);
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function (Request $request) {
            $this->assertSame('sample-account', $request['username']);
            $this->assertStringStartsWith('SKS-', $request['ref_id']);
            $this->assertNotSame('same-retail-reference', $request['ref_id']);
            $this->assertSame('https://h2h.example.test/api/callbacks/digiflazz', $request['cb_url']);
            $this->assertSame(19000, $request['max_price']);
            $this->assertSame(md5('sample-accountsample-shared-key'.$request['ref_id']), $request['sign']);
            $this->assertFalse($request['testing']);

            return Http::response(['data' => [
                'buyer_sku_code' => $request['buyer_sku_code'], 'customer_no' => $request['customer_no'],
                'ref_id' => $request['ref_id'], 'rc' => '00', 'status' => 'Sukses', 'price' => 19000,
            ]]);
        }]);
        $order = app(TransactionService::class)->create($user, [
            'sku' => 'DEMO-ML86', 'ref_id' => 'same-retail-reference', 'destination' => '12345678', 'zone' => '1001',
            'cb_url' => 'https://foreign.example.test',
        ]);
        app(TransactionProcessor::class)->process($order->id);
        $this->assertSame('success', $order->refresh()->status);
        $this->assertSame(10430, app(WalletService::class)->amount($user->id));
        $this->assertTrue($user->refresh()->isSpecial());
        Http::assertSentCount(1);
    }

    public function test_missing_snapshot_or_wrong_key_never_falls_back_to_price_list_or_to_real_orders(): void
    {
        config(['h2h.shared_catalog' => null]);
        $this->artisan('h2h:sync')->assertFailed();
        config(['h2h.catalog_key' => 'different', 'app.url' => 'http://untrusted.test']);
        $this->assertFalse(SharedCatalog::canSend());
        $this->assertFalse(TradingMode::ordersEnabled());
        try {
            app(DigiflazzDriver::class)->transact(['ref_id' => 'invalid']);
            $this->fail('Tidak boleh menghubungi pemasok.');
        } catch (H2hException $error) {
            $this->assertSame(503, $error->http);
        }
        Http::assertNothingSent();
    }
}
