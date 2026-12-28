<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\CredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class ClientCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        require_once resource_path('client/sakustok-sync.php');
    }

    public function test_member_downloads_and_csv_contain_no_supplier_or_secrets(): void
    {
        $this->get('/integrasi/produk.csv')->assertRedirect('/login');
        $this->get('/integrasi/sinkron-katalog')->assertRedirect('/login');
        $this->actingAs(User::factory()->create(['status' => 'frozen']))->get('/integrasi/produk.csv')->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/integrasi')->assertOk()->assertSee('Unduh skrip PHP')->assertSee('Unduh CSV produk');
        $this->get('/integrasi/sinkron-katalog')->assertOk()->assertDownload('sakustok-sync.php');
        Product::where('sku', 'ML86')->update(['name' => '=SUM(1)']);
        $csv = $this->get('/integrasi/produk.csv')->assertOk()->assertDownload('sakustok-produk.csv')->streamedContent();
        $this->assertStringContainsString('sku,name,brand,category,needs_zone,price,status', $csv);
        $this->assertStringContainsString("ML86,'=SUM(1)", $csv);
        $this->assertStringContainsString('19500,active', $csv);
        $this->assertStringNotContainsString('DEMO-ML86', $csv);
        $this->assertStringNotContainsString('DEV-SUCCESS', $csv);
        $this->assertStringNotContainsString('seller', $csv);
    }

    public function test_feed_uses_etag_after_auth_and_client_keeps_only_member_fields(): void
    {
        $member = User::factory()->create();
        $keys = app(CredentialService::class)->issue($member, 'production', ['127.0.0.1'], null);
        $timestamp = (string) now()->timestamp;
        $headers = [
            'X-API-Key' => $keys['key'], 'X-Timestamp' => $timestamp,
            'X-Signature' => hash_hmac('sha256', $timestamp.'.', $keys['secret']),
        ];
        $url = '/api/v1/products';
        $response = $this->get($url, $headers)->assertOk()->assertJsonPath('meta.full', true)
            ->assertJsonPath('meta.count', 4)->assertJsonPath('meta.mode', 'production');
        $etag = $response->headers->get('ETag');
        $this->assertSame('"'.hash('sha256', $response->getContent()).'"', $etag);
        $headers['If-None-Match'] = $etag;
        $this->get($url, $headers)->assertStatus(304)->assertContent('');
        $this->assertDatabaseHas('api_logs', ['status_code' => 304]);
        $this->get($url, [...$headers, 'X-Signature' => 'wrong'])->assertUnauthorized();
        $rows = \SakuStokCatalog::products($response->getContent(), 'production', 1000);
        $item = collect($rows)->firstWhere('sku', 'ML86');
        $this->assertSame(19500, $item['price']);
        $this->assertSame(20500, $item['retail_price']);
        $this->assertTrue($item['needs_zone']);
        $this->assertArrayHasKey('nominal', $item);
        $this->assertArrayNotHasKey('cost', $item);
        $product = Product::where('sku', 'ML86')->firstOrFail();
        $product->price()->update(['price' => 20000]);
        $new = $this->get($url, $headers)->assertOk();
        $this->assertNotSame($etag, $new->headers->get('ETag'));
        $product->sellers()->update(['is_blocked' => true]);
        $changed = $this->get($url, [...$headers, 'If-None-Match' => $new->headers->get('ETag')])->assertOk();
        $this->assertSame('inactive', collect($changed->json('data'))->firstWhere('sku', 'ML86')['status']);
        $this->assertSame(0, DB::table('transactions')->count());
    }

    public function test_client_rejects_incomplete_or_duplicate_snapshots_and_mode_mismatch(): void
    {
        $row = ['sku' => 'DEMO', 'price' => 500, 'name' => 'Uji', 'status' => 'active', 'needs_zone' => false];
        $meta = ['mode' => 'sandbox', 'currency' => 'IDR', 'count' => 1, 'full' => true];
        foreach ([
            [[...$meta, 'count' => 2], [$row]], [[...$meta, 'count' => 2], [$row, $row]],
            [[...$meta, 'mode' => 'production'], [$row]], [$meta, [[...$row, 'price' => 5.5]]],
            [[...$meta, 'full' => false], [$row]],
        ] as [$metadata, $data]) {
            $body = json_encode(['success' => true, 'code' => '00', 'meta' => $metadata, 'data' => $data]);
            try {
                \SakuStokCatalog::products($body, 'sandbox', 500);
                $this->fail('Katalog tidak valid seharusnya ditolak.');
            } catch (RuntimeException $error) {
                $this->assertNotEmpty($error->getMessage());
            }
        }
    }
}
