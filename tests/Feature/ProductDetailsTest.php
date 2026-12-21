<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProductDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private const DETAILS = ['description' => 'Paket & bonus', 'process_estimate' => 12, 'notes' => 'Periksa ID pemain.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->product = Product::where('sku', 'ML86')->sole();
    }

    public function test_admin_can_create_update_and_clear_plain_text_details(): void
    {
        $input = ['category_id' => $this->product->category_id, 'brand' => 'Uji', 'name' => 'Paket 1',
            'needs_zone' => 0, 'status' => 'inactive', 'min_margin' => 500, 'price' => 10500, 'locked' => 1];
        $create = ['sku' => 'TST-001'] + $input + self::DETAILS;
        $this->actingAs(User::factory()->create())->post('/admin/produk', $create)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->post('/admin/produk', $create)
            ->assertSessionHasNoErrors()->assertSessionHas('notice');
        $product = Product::where('sku', 'TST-001')->sole();
        $url = '/admin/produk/'.$product->id;
        $this->get($url)->assertOk()->assertSee('Paket & bonus')->assertSee('Periksa ID pemain.');
        $this->assertDatabaseHas('products', ['id' => $product->id] + self::DETAILS);

        foreach ([
            ['description' => str_repeat('a', 1001), 'notes' => str_repeat('b', 501), 'process_estimate' => 0],
            ['description' => '<b>tebal</b>', 'notes' => '<script>alert(1)</script>', 'process_estimate' => '1.5'],
        ] as $bad) {
            $this->post($url, $input + $bad)->assertSessionHasErrors(array_keys($bad));
            $this->assertDatabaseHas('products', ['id' => $product->id] + self::DETAILS);
        }

        $changes = ['description' => str_repeat('a', 1000), 'notes' => str_repeat('b', 500), 'process_estimate' => 65535];
        $this->post($url, $input + $changes)->assertSessionHas('notice');
        $this->post($url, $input)->assertSessionHas('notice');
        $this->assertDatabaseHas('products', ['id' => $product->id] + $changes);
        $clear = array_fill_keys(array_keys($changes), null);
        $this->post($url, $input + $clear)->assertSessionHas('notice');
        $this->assertDatabaseHas('products', ['id' => $product->id] + $clear);
    }

    public function test_public_and_member_views_escape_details_and_hide_unsellable_products(): void
    {
        Queue::fake();
        $this->product->update(['notes' => '<em>Catatan lama</em>'] + self::DETAILS);
        $url = '/katalog/game/mobile-legends';
        $this->get($url)->assertOk()->assertSee('Paket & bonus')->assertSee('Estimasi proses 12 menit')
            ->assertSee('<em>Catatan lama</em>')->assertDontSee('<em>Catatan lama</em>', false)
            ->assertDontSee('19.500')->assertDontSee('19500');
        $member = User::factory()->create();
        app(WalletService::class)->creditDeposit($member->id, 1, 50000);
        $this->actingAs($member)->post('/order', ['sku' => 'ML86', 'destination' => '0012345',
            'zone' => '1001', 'max_price' => 19500, 'ref_id' => 'DETAIL-1'])->assertRedirect('/riwayat');
        foreach (['/beli?sku=ML86', '/daftar-harga', '/riwayat/'.Transaction::sole()->id] as $path) {
            $this->get($path)->assertOk()->assertSee('Paket & bonus')->assertSee('Estimasi proses 12 menit')
                ->assertSee('<em>Catatan lama</em>')->assertDontSee('<em>Catatan lama</em>', false);
        }
        $this->product->sellers()->update(['is_blocked' => true]);
        $this->get($url)->assertDontSee('Paket & bonus');
    }

    public function test_optional_fields_are_documented_for_integrators(): void
    {
        $spec = \Symfony\Component\Yaml\Yaml::parseFile(base_path('docs/openapi.yaml'));
        $product = $spec['components']['schemas']['Product'];
        $guide = $this->get('/docs')->assertOk();
        foreach (['description' => 'string', 'notes' => 'string', 'process_estimate' => 'integer'] as $key => $type) {
            $guide->assertSee($key);
            $this->assertNotContains($key, $product['required']);
            $this->assertTrue($product['properties'][$key]['nullable']);
            $this->assertSame($type, $product['properties'][$key]['type']);
        }
    }

    public function test_api_fields_are_nullable_additive_and_change_the_etag(): void
    {
        require_once resource_path('client/sakustok-sync.php');
        $keys = app(CredentialService::class)->issue(User::factory()->create(), 'production', ['127.0.0.1'], null);
        $timestamp = (string) now()->timestamp;
        $headers = ['X-API-Key' => $keys['key'], 'X-Timestamp' => $timestamp,
            'X-Signature' => hash_hmac('sha256', $timestamp.'.', $keys['secret'])];
        $url = '/api/v1/products';
        $before = $this->get($url, $headers)->assertOk();
        $row = collect($before->json('data'))->firstWhere('sku', 'ML86');
        foreach (array_keys(self::DETAILS) as $key) {
            $this->assertArrayHasKey($key, $row);
            $this->assertNull($row[$key]);
        }
        $this->product->update(self::DETAILS);
        $after = $this->get($url, $headers + ['If-None-Match' => $before->headers->get('ETag')])->assertOk();
        $this->assertSame(array_replace($row, self::DETAILS), collect($after->json('data'))->firstWhere('sku', 'ML86'));
        $legacy = \SakuStokCatalog::products($after->getContent(), 'production', 1000);
        $this->assertSame(20500, collect($legacy)->firstWhere('sku', 'ML86')['retail_price']);
    }
}
