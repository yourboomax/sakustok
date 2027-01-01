<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminCatalog;
use App\Services\CatalogService;
use App\Services\CredentialService;
use App\Services\TransactionProcessor;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProductArchiveTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private User $admin;

    private User $member;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->product = Product::where('sku', 'ML86')->sole();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create();
        $this->url = '/admin/produk/'.$this->product->id;
    }

    public function test_only_admin_can_archive_in_current_environment_with_reason(): void
    {
        $reason = ['reason' => 'Tidak dijual lagi'];
        $this->actingAs($this->member)->post($this->url.'/arsip', $reason)->assertForbidden();
        $this->actingAs($this->admin)->get($this->url.'/arsip')->assertOk()->assertSee('Alasan pengarsipan');
        $this->post($this->url.'/arsip', ['reason' => '   '])->assertSessionHasErrors('reason');
        $this->post($this->url.'/arsip', ['reason' => str_repeat('a', 501)])->assertSessionHasErrors('reason');
        $sandbox = Product::where('environment', 'sandbox')->firstOrFail();
        $this->post('/admin/produk/'.$sandbox->id.'/arsip', $reason)->assertNotFound();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.archived']);
        $this->assertNotSoftDeleted($this->product);
        $this->post($this->url.'/arsip', $reason)->assertRedirect('/admin/produk/arsip');
        $this->post($this->url.'/arsip', $reason)->assertNotFound();
        $this->assertSoftDeleted($this->product);
        $audit = DB::table('audit_logs')->where('action', 'product.archived')->sole();
        $this->assertEquals($this->admin->id, $audit->actor_id);
        $this->assertEquals($this->product->id, $audit->subject_id);
        $this->assertSame($reason['reason'], json_decode($audit->after, true)['reason']);
        $this->get('/admin/produk?status=archived')->assertRedirect('/admin/produk/arsip');
        $this->get('/admin/produk/arsip')->assertOk()->assertSee('ML86')->assertSee('Pulihkan produk');
        $this->get($this->url)->assertNotFound();
        $this->actingAs($this->member)->post($this->url.'/pulihkan')->assertForbidden();
    }

    public function test_archive_preserves_history_and_replays_but_blocks_new_sales_until_restored(): void
    {
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->member->id, 1, 50000);
        $input = ['sku' => 'ML86', 'ref_id' => 'OLD-1', 'destination' => '0012345', 'zone' => '1001', 'max_price' => 19500];
        $this->actingAs($this->member)->post('/order', $input)->assertRedirect('/riwayat');
        $order = Transaction::sole();
        $this->assertSame('success', $order->status);
        $sellers = $this->product->sellers()->orderBy('id')->pluck('cost', 'id');
        $this->actingAs($this->admin)->post($this->url.'/arsip', ['reason' => 'Uji'])->assertSessionHas('notice');
        $this->actingAs($this->member)->get('/riwayat')->assertSee($this->product->name)->assertDontSee('Beli lagi');
        $this->get('/riwayat/'.$order->id)->assertOk()->assertSee($this->product->name);
        $this->get('/riwayat/'.$order->id.'/beli-lagi')->assertNotFound();
        $this->post('/order', $input)->assertRedirect('/riwayat');
        $new = ['ref_id' => 'NEW-1'] + $input;
        $this->post('/order', $new)->assertSessionHasErrors('h2h');
        $this->assertSame(30500, $wallet->amount($this->member->id));
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('balance_mutations', 2);
        $this->actingAs($this->admin)->post($this->url.'/pulihkan')->assertRedirect($this->url);
        $this->post($this->url.'/pulihkan')->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.restored', 'subject_id' => $this->product->id]);
        $this->assertNotSoftDeleted($this->product);
        $this->assertSame($sellers->all(), $this->product->sellers()->orderBy('id')->pluck('cost', 'id')->all());
        $this->assertSame(19500, $this->product->price()->sole()->price);
        $this->actingAs($this->member)->post('/order', $new)->assertRedirect('/riwayat');
        $this->assertSame(11000, $wallet->amount($this->member->id));
    }

    public function test_archived_mapping_survives_mock_sync_without_relisting(): void
    {
        $this->actingAs($this->admin)->post($this->url.'/arsip', ['reason' => 'Uji'])->assertSessionHas('notice');
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->assertSoftDeleted($this->product);
        $this->get('/admin/katalog?status=mapped')->assertOk()->assertSee('Arsip ML86');
        $this->assertSame(19500, $this->product->price()->sole()->price);
        $this->assertNotEmpty($this->product->sellers()->get());
        $this->assertDatabaseCount('products', 8);
    }

    public function test_archiving_between_catalog_read_and_debit_blocks_the_order(): void
    {
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->member->id, 1, 50000);
        $selected = app(CatalogService::class)->product('ML86', 'production');
        $this->partialMock(CatalogService::class)->shouldReceive('product')->once()
            ->andReturnUsing(function () use ($selected) {
                app(AdminCatalog::class)->archiveProduct($this->admin, $selected->id, 'Uji');

                return $selected;
            });
        $this->actingAs($this->member)->post('/order', [
            'sku' => 'ML86', 'ref_id' => 'RACE', 'destination' => '0012345', 'zone' => '1001', 'max_price' => 19500,
        ])->assertSessionHasErrors('h2h');
        $this->assertSoftDeleted($this->product);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(50000, $wallet->amount($this->member->id));
    }

    public function test_paid_pending_order_can_finish_after_archive(): void
    {
        Queue::fake();
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->member->id, 1, 50000);
        $this->actingAs($this->member)->post('/order', [
            'sku' => 'ML86', 'ref_id' => 'WAITING', 'destination' => '0012345', 'zone' => '1001', 'max_price' => 19500,
        ])->assertRedirect('/riwayat');
        $order = Transaction::sole();
        $this->assertSame('pending', $order->status);
        $this->actingAs($this->admin)->post($this->url.'/arsip', ['reason' => 'Uji'])->assertSessionHas('notice');
        app(TransactionProcessor::class)->process($order->id);
        $this->assertSame('success', $order->refresh()->status);
        $this->assertSame(30500, $wallet->amount($this->member->id));
        $this->assertDatabaseCount('balance_mutations', 2);
    }

    public function test_archived_items_disappear_from_catalogs_and_api(): void
    {
        $key = app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], null);
        $timestamp = (string) now()->timestamp;
        $api = function (string $path, array $input = []) use ($key, $timestamp) {
            $body = $input ? json_encode($input) : '';

            return $this->call($input ? 'POST' : 'GET', '/api/v1/'.$path, [], [], [], [
                'HTTP_X_API_KEY' => $key['key'], 'HTTP_X_TIMESTAMP' => $timestamp,
                'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, $key['secret']),
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], $body);
        };
        $api('products')->assertOk()->assertJsonFragment(['sku' => 'ML86']);
        $this->product->update(['description' => 'Paket spesial']);
        $this->get('/katalog/game/mobile-legends')->assertOk()->assertSee('Paket spesial');
        $this->actingAs($this->admin)->post($this->url.'/arsip', ['reason' => 'Uji'])->assertSessionHas('notice');
        $this->get('/katalog/game/mobile-legends')->assertDontSee('Paket spesial');
        $this->actingAs($this->member)->get('/daftar-harga')->assertOk()->assertDontSee('ML86');
        $this->get('/beli?layanan=game&brand=Mobile%20Legends')->assertOk()->assertDontSee('Paket spesial');
        $api('products')->assertOk()->assertJsonMissing(['sku' => 'ML86']);
        $api('transactions', ['sku' => 'ML86', 'ref_id' => 'API-01', 'destination' => '0012345', 'zone' => '1001'])
            ->assertNotFound()->assertJsonPath('code', '21');
        $this->assertDatabaseCount('transactions', 0);
        $this->actingAs($this->admin)->post($this->url.'/pulihkan')->assertSessionHas('notice');
        $api('products')->assertOk()->assertJsonFragment(['sku' => 'ML86']);
        $this->get('/katalog/game/mobile-legends')->assertOk()->assertSee('Paket spesial');
    }
}
