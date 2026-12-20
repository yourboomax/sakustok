<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class MilestoneOneSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_untrusted_proxy_cannot_spoof_client_ip_or_https_scheme(): void
    {
        Route::get('/_test/proxy-info', fn () => [
            'ip' => request()->ip(),
            'secure' => request()->secure(),
        ]);

        config(['security.trusted_proxies' => '']);

        $this->get('/_test/proxy-info', [
            'X-Forwarded-For' => '203.0.113.50',
            'X-Forwarded-Proto' => 'https',
        ])->assertOk()
            ->assertJson(['ip' => '127.0.0.1', 'secure' => false]);

        config(['security.trusted_proxies' => '*']);

        $this->get('/_test/proxy-info', [
            'X-Forwarded-For' => '203.0.113.50',
            'X-Forwarded-Proto' => 'https',
        ])->assertOk()
            ->assertJson(['ip' => '127.0.0.1', 'secure' => false]);

        config(['security.trusted_proxies' => '10.10.0.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->get('/_test/proxy-info', [
                'X-Forwarded-For' => '203.0.113.50',
                'X-Forwarded-Proto' => 'https',
            ])->assertOk()
            ->assertJson(['ip' => '198.51.100.99', 'secure' => false]);
    }

    public function test_trusted_proxy_exposes_real_client_ip_and_https_scheme(): void
    {
        Route::get('/_test/proxy-info', fn () => [
            'ip' => request()->ip(),
            'secure' => request()->secure(),
        ]);

        config(['security.trusted_proxies' => '10.10.0.0/24']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.25'])
            ->get('/_test/proxy-info', [
                'X-Forwarded-For' => '203.0.113.77',
                'X-Forwarded-Proto' => 'https',
            ])->assertOk()
            ->assertJson(['ip' => '203.0.113.77', 'secure' => true]);
    }

    public function test_force_https_honors_trusted_proxy_and_blocks_spoofed_untrusted_proxy(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['security.trusted_proxies' => '10.10.0.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
            ->get('http://sakustok.id/login', [
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-For' => '203.0.113.88',
            ])->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])
            ->get('http://sakustok.id/login', [
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-For' => '203.0.113.88',
            ])->assertStatus(301)
            ->assertRedirect('https://sakustok.id/login');
    }

    public function test_transaction_model_hides_internal_fields_and_casts_cost_to_integer(): void
    {
        $user = User::factory()->create();
        $category = Category::create(['name' => 'Game', 'slug' => 'game', 'type' => 'game']);
        $product = Product::create([
            'category_id' => $category->id, 'sku' => 'SKU-SER-1', 'environment' => 'mock',
            'name' => 'Item', 'brand' => 'Brand', 'status' => 'active',
        ]);
        $trx = Transaction::create([
            'trx_id' => 'SKS-SER-1', 'user_id' => $user->id, 'ref_id' => 'REF-SER-1',
            'sku' => 'SKU-SER-1', 'environment' => 'mock', 'max_cost' => '15000',
            'product_id' => $product->id, 'destination' => '123456', 'price' => '20000', 'cost' => '14500',
            'status' => 'success', 'channel' => 'api', 'mode' => 'production',
            'buyer_hash' => str_repeat('a', 64), 'send_token' => '01J00000000000000000000000',
            'needs_review' => true, 'supplier_product_id' => null,
        ]);

        $this->assertIsInt($trx->cost);
        $this->assertSame(14500, $trx->cost);
        $this->assertIsInt($trx->price);
        $this->assertIsInt($trx->max_cost);

        $array = $trx->toArray();
        foreach (['buyer_hash', 'send_token', 'cost', 'max_cost', 'needs_review', 'supplier_product_id'] as $secretField) {
            $this->assertArrayNotHasKey($secretField, $array);
        }
        $this->assertSame(['trx_id', 'ref_id', 'sku', 'destination', 'zone', 'price', 'status', 'sn', 'message', 'created_at'], array_keys($trx->memberData()));
    }

    public function test_member_status_component_renders_indonesian_product_labels(): void
    {
        $this->assertStringContainsString('Tersedia', Blade::render('<x-member-status value="active" />'));
        $this->assertStringContainsString('Tidak Aktif', Blade::render('<x-member-status value="inactive" />'));
        $this->assertStringContainsString('Gangguan', Blade::render('<x-member-status value="disturbed" />'));
        $this->assertStringNotContainsString('>active<', Blade::render('<x-member-status value="active" />'));
    }

    public function test_frozen_account_keeps_read_only_web_access_and_cannot_mutate_finances_or_use_h2h_api(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $keys = app(CredentialService::class)->issue($user, 'production', ['127.0.0.1'], null);
        $user->forceFill(['status' => 'frozen'])->save();
        Balance::create(['user_id' => $user->id, 'amount' => 50000]);

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);

        foreach (['/dashboard', '/riwayat', '/mutasi', '/deposit/riwayat', '/laporan', '/daftar-harga'] as $page) {
            $this->get($page)->assertOk();
        }

        // Tindakan finansial dan ekspor integrasi wajib ditolak.
        $this->post('/order', [
            'ref_id' => 'FRZ-1', 'sku' => 'ML86', 'destination' => '123456', 'max_price' => 20000,
        ])->assertSessionHasErrors('h2h');
        $this->post('/deposit', ['method' => 'QRIS', 'amount' => 50000])->assertSessionHasErrors('h2h');
        $this->post('/integrasi', ['password' => 'password', 'mode' => 'sandbox'])->assertSessionHasErrors('h2h');
        // Majukan waktu agar throttle rute tanpa prefix terpisah tidak menutupi assertion 403 bisnis.
        $this->travel(2)->minutes();
        $this->post('/testimoni', ['display_name' => 'Beku', 'quote' => 'Ulasan akun dibekukan.', 'consent' => '1'])->assertForbidden();
        $this->get('/integrasi/produk.csv')->assertForbidden();
        $this->get('/integrasi/sinkron-katalog')->assertForbidden();

        // API H2H wajib menolak akun frozen.
        $timestamp = (string) now()->timestamp;
        $this->get('/api/v1/balance', [
            'X-API-Key' => $keys['key'], 'X-Timestamp' => $timestamp,
            'X-Signature' => hash_hmac('sha256', $timestamp.'.', $keys['secret']),
        ])->assertUnauthorized()->assertJsonPath('code', '13');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('deposits', 0);
        $this->assertDatabaseHas('balances', ['user_id' => $user->id, 'amount' => 50000]);
    }
}
