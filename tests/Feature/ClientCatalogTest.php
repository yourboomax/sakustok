<?php

namespace Tests\Feature;

use App\Models\Category;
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

    public function test_social_feed_is_separate_and_exposes_only_the_input_instructions(): void
    {
        $category = Category::firstOrCreate(['slug' => 'social'], ['type' => 'social', 'name' => 'Sosial Media']);
        $product = Product::create(['sku' => 'SOC-1', 'name' => 'Komentar pilihan', 'brand' => 'Instagram',
            'category_id' => $category->id, 'environment' => 'mock', 'status' => 'active', 'needs_zone' => false,
            'input_profile' => 'social', 'service' => 'komentar', 'min_qty' => 10, 'max_qty' => 1000, 'extra_input' => 'comments']);
        $product->price()->create(['tier' => 'public', 'price' => 5501, 'min_margin' => 500]);
        $member = User::factory()->create();
        $keys = app(CredentialService::class)->issue($member, 'production', ['127.0.0.1'], null);
        $time = (string) now()->timestamp;
        $headers = ['X-API-Key' => $keys['key'], 'X-Timestamp' => $time,
            'X-Signature' => hash_hmac('sha256', $time.'.', $keys['secret'])];
        $packages = $this->get('/api/v1/products', $headers)->assertOk()->assertJsonPath('meta.count', 4)->assertJsonMissing(['sku' => 'SOC-1']);
        $url = '/api/v1/services';
        $feed = $this->get($url, $headers)->assertOk()->assertJsonPath('meta.price_unit', 'per_1000')->assertJsonPath('meta.count', 1)
            ->assertJsonPath('data.0.extra_data.type', 'comments')->assertJsonPath('data.0.extra_data.one_line_per_unit', true)
            ->assertJsonMissingPath('data.0.needs_zone')->assertJsonMissingPath('data.0.cost');
        $etag = $feed->headers->get('ETag');
        $this->assertSame('"'.hash('sha256', $feed->getContent()).'"', $etag);
        $this->get($url, [...$headers, 'If-None-Match' => $etag])->assertStatus(304)->assertContent('');
        $this->get($url, [...$headers, 'If-None-Match' => $etag, 'X-Signature' => 'wrong'])->assertUnauthorized();
        $this->get('/api/v1/products/SOC-1', $headers)->assertOk()->assertJsonPath('data.min_qty', 10)->assertJsonPath('data.max_qty', 1000)
            ->assertJsonPath('data.price_unit', 'per_1000')->assertJsonPath('data.destination.format', 'social');
        $row = \SakuStokCatalog::products($feed->getContent(), 'production', 999, 'services')[0];
        $this->assertSame(5501, $row['price']);
        $this->assertSame(6500, $row['retail_price']);
        $this->assertSame('komentar', $row['service']);
        $this->assertSame('per_1000', $row['price_unit']);
        $this->assertSame('comments', $row['extra_data']['type']);
        $product->update(['max_qty' => 500, 'extra_input' => null]);
        $updated = $this->get($url, [...$headers, 'If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $updated->headers->get('ETag'));
        $this->assertNull(\SakuStokCatalog::products($updated->getContent(), 'production', 0, 'services')[0]['extra_data']);
        $this->get('/api/v1/products', [...$headers, 'If-None-Match' => $packages->headers->get('ETag')])->assertStatus(304);
        $csv = $this->actingAs($member)->get('/integrasi/produk.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('price_unit,min_qty,max_qty,extra_data,service', $csv);
        $this->assertStringContainsString('per_1000,10,500,,komentar', $csv);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_client_does_not_mix_price_units_or_keep_private_fields(): void
    {
        $field = ['type' => 'usernames', 'label' => 'Daftar username', 'help' => 'Satu per baris.', 'multiline' => true, 'one_line_per_unit' => true];
        $row = ['sku' => 'SOC-2', 'name' => 'Pilihan', 'brand' => 'Instagram', 'category' => 'social', 'status' => 'active',
            'price' => 500, 'price_unit' => 'per_1000', 'service' => 'komentar', 'min_qty' => 5, 'max_qty' => 4294967295, 'extra_data' => $field];
        $meta = ['mode' => 'production', 'currency' => 'IDR', 'count' => 1, 'full' => true, 'price_unit' => 'per_1000'];
        $encode = fn (array $data, array $metadata) => json_encode(['success' => true, 'code' => '00', 'meta' => $metadata, 'data' => [$data]], JSON_THROW_ON_ERROR);
        $body = $encode([...$row, 'cost' => 200, 'extra_data' => [...$field, 'value' => 'pribadi']], $meta);
        $this->assertEquals([...$row, 'retail_price' => 500], \SakuStokCatalog::products($body, 'production', 0, 'services')[0]);
        foreach ([
            ['products', $row, $meta], ['services', $row, [...$meta, 'price_unit' => 'per_order']],
            ['services', [...$row, 'price_unit' => 'per_order'], $meta], ['services', [...$row, 'max_qty' => 4], $meta],
            ['services', [...$row, 'min_qty' => '5'], $meta], ['services', [...$row, 'max_qty' => 4294967296], $meta],
            ['services', [...$row, 'extra_data' => 'pribadi'], $meta], ['services', array_diff_key($row, ['extra_data' => true]), $meta],
            ['services', [...$row, 'extra_data' => [...$field, 'type' => 'unknown']], $meta],
            ['services', [...$row, 'extra_data' => [...$field, 'one_line_per_unit' => false]], $meta],
        ] as [$catalog, $data, $metadata]) {
            try {
                \SakuStokCatalog::products($encode($data, $metadata), 'production', 0, $catalog);
                $this->fail('Katalog dengan satuan atau syarat keliru seharusnya ditolak.');
            } catch (RuntimeException $error) {
                $this->assertNotEmpty($error->getMessage());
            }
        }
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
