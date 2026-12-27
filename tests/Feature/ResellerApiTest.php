<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ResellerApiTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->member = User::factory()->create();
        app(WalletService::class)->creditDeposit($this->member->id, 1, 200000);
        $this->keys = app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], null);
    }

    private function api(string $path, ?array $body = null, ?array $keys = null): TestResponse
    {
        $keys ??= $this->keys;
        $raw = $body === null ? '' : ($body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR));
        $time = (string) now()->timestamp;

        return $this->call($body === null ? 'GET' : 'POST', '/api/v1/'.$path, [], [], [], [
            'HTTP_X_API_KEY' => $keys['key'], 'HTTP_X_TIMESTAMP' => $time, 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.'.$raw, $keys['secret']),
        ], $raw);
    }

    private function buy(User $user, string $ref, string $sku = 'FF70'): Transaction
    {
        return app(TransactionService::class)->create($user, ['ref_id' => $ref, 'sku' => $sku, 'destination' => '0012345']);
    }

    public function test_one_product_shows_the_account_price_and_the_exact_input_format(): void
    {
        $this->api('products/ML86')->assertOk()->assertJsonPath('data.price', 19500)->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.destination', ['format' => 'numeric', 'pattern' => '^[0-9]{3,32}$'])
            ->assertJsonPath('data.zone', ['format' => 'numeric', 'pattern' => '^[0-9]{1,12}$', 'label' => 'Zone ID']);
        foreach (['ml86', 'TIDAK-ADA', 'TEST-SUCCESS'] as $sku) {
            $this->api('products/'.$sku)->assertNotFound()->assertJsonPath('code', '21');
        }
        $this->assertStringNotContainsString('DEMO-ML86', $this->api('products/ML86')->getContent());
    }

    public function test_categories_only_count_products_that_can_be_ordered(): void
    {
        $this->api('categories')->assertOk()->assertJsonPath('data', [
            ['category' => 'game', 'products' => 3, 'brands' => [['brand' => 'Free Fire', 'products' => 1], ['brand' => 'Mobile Legends', 'products' => 2]]],
            ['category' => 'pulsa', 'products' => 1, 'brands' => [['brand' => 'Telkomsel', 'products' => 1]]],
        ]);
        Product::where('sku', 'ML172')->sole()->sellers()->update(['is_active' => false]);
        Product::where('sku', 'TSEL10')->update(['status' => 'inactive']);
        $this->api('categories')->assertJsonPath('data', [
            ['category' => 'game', 'products' => 2, 'brands' => [['brand' => 'Free Fire', 'products' => 1], ['brand' => 'Mobile Legends', 'products' => 1]]],
        ]);
    }

    public function test_order_history_is_paged_filtered_and_limited_to_the_key_owner(): void
    {
        $other = User::factory()->create();
        app(WalletService::class)->creditDeposit($other->id, 2, 50000);
        $this->buy($other, 'ORANG-LAIN');
        foreach (range(1, 5) as $i) {
            $this->buy($this->member, 'INV-'.$i, $i === 5 ? 'TSEL10' : 'FF70');
        }
        $first = $this->api('transactions/search', ['limit' => 2])->assertOk()->assertJsonPath('meta.count', 2);
        $this->assertSame(['INV-5', 'INV-4'], $first->json('data.*.ref_id'));
        $cursor = $first->json('meta.next_cursor');
        $second = $this->api('transactions/search', ['limit' => 2, 'cursor' => $cursor])->assertOk();
        $this->assertSame(['INV-3', 'INV-2'], $second->json('data.*.ref_id'));
        $last = $this->api('transactions/search', ['limit' => 2, 'cursor' => $second->json('meta.next_cursor')]);
        $this->assertSame(['INV-1'], $last->json('data.*.ref_id'));
        $last->assertJsonPath('meta.next_cursor', null);

        $this->assertSame(['INV-5'], $this->api('transactions/search', ['sku' => 'TSEL10'])->json('data.*.ref_id'));
        $this->assertSame([], $this->api('transactions/search', ['status' => 'success'])->json('data'));
        $this->assertCount(5, $this->api('transactions/search', [])->json('data'));
        $this->assertSame([], $this->api('transactions/search', ['until' => now('Asia/Jakarta')->subDay()->toDateString()])->json('data'));

        // Cursor terikat ke akun, mode dan jenis daftar.
        $foreign = app(CredentialService::class)->issue($other, 'production', ['127.0.0.1'], null);
        $this->api('transactions/search', ['cursor' => $cursor], $foreign)->assertStatus(422)->assertJsonPath('code', '23');
        $this->api('mutations/search', ['cursor' => $cursor])->assertStatus(422)->assertJsonPath('code', '23');
        foreach ([['limit' => 101], ['status' => 'aneh'], ['from' => '27-12-2026'], ['cursor' => 'rusak'], ['from' => '2026-12-20', 'until' => '2026-12-01']] as $body) {
            $this->api('transactions/search', $body)->assertStatus(422)->assertJsonPath('code', '23');
        }
    }

    public function test_history_query_count_does_not_grow_with_the_number_of_orders(): void
    {
        $count = function (): int {
            // SN beraksen memerlukan jenis produk, jadi baris seperti ini yang dulu menambah kueri.
            DB::table('transactions')->update(['status' => 'success', 'sn' => 'Kodé-1']);
            // Di MySQL, permintaan kedua dalam detik yang sama memeriksa kunci sekali lagi dan menambah satu kueri.
            $this->travel(1)->seconds();
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->assertSame(['Kodé-1'], array_unique($this->api('transactions/search', [])->assertOk()->json('data.*.sn')));

            return count(DB::getQueryLog());
        };
        $this->buy($this->member, 'INV-1');
        $count();
        $before = $count();
        foreach (range(2, 12) as $i) {
            $this->buy($this->member, 'INV-'.$i);
        }
        $this->assertSame($before, $count());
    }

    public function test_mutations_carry_the_order_reference_and_never_leak_internal_notes(): void
    {
        $this->buy($this->member, 'INV-1');
        $data = $this->api('mutations/search', [])->assertOk()->assertJsonPath('meta', ['mode' => 'production', 'count' => 2, 'next_cursor' => null])->json('data');
        $this->assertSame([['purchase', -9500, 190500, 'INV-1'], ['deposit', 200000, 200000, null]],
            array_map(fn ($row) => [$row['type'], $row['amount'], $row['balance_after'], $row['ref_id']], $data));
        $this->assertSame(['type', 'label', 'amount', 'balance_after', 'ref_id', 'created_at'], array_keys($data[0]));
        $this->assertSame(['deposit'], $this->api('mutations/search', ['type' => 'deposit'])->json('data.*.type'));
        $this->api('mutations/search', ['type' => 'status'])->assertStatus(422);
        $sandbox = app(CredentialService::class)->issue($this->member, 'sandbox', [], null);
        $this->api('mutations/search', [], $sandbox)->assertOk()->assertJsonPath('data', []);
        $this->api('transactions/search', [], $sandbox)->assertOk()->assertJsonPath('data', []);
    }

    public function test_player_names_are_checked_live_only_for_supported_games(): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy-key',
            'h2h.callback_secret' => 'test-only', 'partners.vip.enabled' => true, 'partners.vip.id' => 'vip-id', 'partners.vip.key' => 'vip-key']);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        Product::where('environment', 'mock')->update(['environment' => 'live']);
        $reply = ['result' => true, 'data' => 'Pemain Uji'];
        Http::fake(['https://vip-reseller.co.id/api/game-feature' => function (Request $request) use (&$reply) {
            $this->assertSame(['get-nickname', 'mobile-legends'], [$request['type'], $request['code']]);

            return $reply === null ? Http::response('gangguan', 500) : Http::response($reply);
        }]);
        $input = ['sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001'];
        $this->api('check-id', $input)->assertOk()->assertJsonPath('data.nickname', 'Pemain Uji')->assertJsonPath('data.simulated', false);
        $this->api('check-id', $input)->assertOk();
        Http::assertSentCount(1);
        $reply = ['result' => false, 'data' => null, 'message' => 'Tidak ditemukan'];
        $this->api('check-id', [...$input, 'destination' => '999999'])->assertStatus(422)->assertJsonPath('code', '23');
        $reply = null;
        $this->api('check-id', [...$input, 'destination' => '888888'])->assertStatus(503)->assertJsonPath('code', '22');
        $this->api('check-id', ['sku' => 'TSEL10', 'destination' => '081234567890'])->assertStatus(503)->assertJsonPath('code', '22');
        Http::assertSentCount(3);
    }
}
