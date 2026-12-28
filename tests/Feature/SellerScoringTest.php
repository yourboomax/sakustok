<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\SellerScoring;
use App\Services\TradingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SellerScoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function attempt(int $sellerId, string $result, string $environment = 'live', int $seconds = 10): void
    {
        $user = User::factory()->create();
        $seller = DB::table('supplier_products')->find($sellerId);
        $product = Product::findOrFail($seller->product_id);
        $product->update(['environment' => 'live']);
        DB::table('supplier_products')->where('id', $sellerId)->update(['supplier' => 'digiflazz']);
        $orderId = DB::table('transactions')->insertGetId([
            'trx_id' => 'TRX-'.uniqid(), 'user_id' => $user->id, 'product_id' => $product->id, 'ref_id' => 'INV-'.uniqid(), 'sku' => $product->sku,
            'destination' => '0012345', 'price' => 19500, 'cost' => 19000, 'max_cost' => 19500, 'status' => 'success',
            'mode' => 'production', 'environment' => $environment, 'created_at' => now()->subSeconds($seconds),
            'finalized_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transaction_attempts')->insert([
            'transaction_id' => $orderId, 'supplier_product_id' => $sellerId, 'supplier_ref_id' => 'S'.uniqid(),
            'result' => $result, 'created_at' => now()->subSeconds($seconds), 'updated_at' => now(),
        ]);
    }

    public function test_command_writes_scores(): void
    {
        $sellers = DB::table('supplier_products')->orderBy('id')->limit(3)->pluck('id');
        [$good, $bad] = [$sellers[0], $sellers[1]];

        for ($i = 0; $i < 6; $i++) {
            $this->attempt($good, $i < 5 ? 'success' : 'failed', seconds: 5);
            $this->attempt($bad, $i < 1 ? 'success' : 'failed', seconds: 90);
            // Data sandbox tidak boleh memengaruhi skor produksi.
            $this->attempt($good, 'failed', environment: 'sandbox');
        }

        $this->assertSame(2, app(SellerScoring::class)->scoreAll());
        $scores = DB::table('seller_scores')->pluck('score', 'supplier_product_id');
        $this->assertGreaterThan($scores[$bad], $scores[$good]);
        $this->assertSame(6, DB::table('seller_scores')->where('supplier_product_id', $good)->value('attempts'));
        $this->assertSame(5, DB::table('seller_scores')->where('supplier_product_id', $good)->value('successes'));
        $this->assertLessThanOrEqual(1000, $scores[$good]);
        $this->assertGreaterThanOrEqual(0, $scores[$bad]);
        // Seller tanpa sampel tidak mendapat baris skor.
        $this->assertNull(DB::table('seller_scores')->where('supplier_product_id', $sellers[2])->first());
    }

    public function test_seller_rating_prefers_fast_successful_seller(): void
    {
        $seller = DB::table('supplier_products')->orderBy('id')->first();
        $before = DB::table('supplier_products')->orderBy('id')->pluck('priority', 'id')->all();
        for ($i = 0; $i < 3; $i++) {
            $this->attempt($seller->id, 'success');
        }

        $this->artisan('h2h:score-sellers')->assertSuccessful();
        $this->assertNotNull(DB::table('seller_scores')->where('supplier_product_id', $seller->id)->value('scored_at'));
        $this->assertSame($before, DB::table('supplier_products')->orderBy('id')->pluck('priority', 'id')->all());
    }

    public function test_admin_product_page_shows_seller_score(): void
    {
        $product = Product::whereHas('sellers')->where('environment', TradingMode::current())->firstOrFail();
        $seller = $product->sellers()->first();
        DB::table('seller_scores')->insert(['supplier_product_id' => $seller->id, 'attempts' => 4, 'successes' => 3,
            'failures' => 1, 'avg_final_seconds' => 7, 'score' => 812, 'scored_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get('/admin/produk/'.$product->id.'/seller')->assertOk()->assertSeeText('Skor 812/1000 (3/4 sukses)');
    }
}
