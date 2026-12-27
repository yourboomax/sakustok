<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResellerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed();
    }

    public function test_favorites_are_private_idempotent_and_filtered_before_pagination(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $data = ['sku' => 'ML86', 'save' => 1, 'user_id' => $other->id];
        $this->actingAs($owner)->post('/favorit', $data)->assertRedirect();
        $this->post('/favorit', $data)->assertRedirect();
        $this->assertDatabaseCount('product_favorites', 1);
        $this->actingAs($other)->get('/daftar-harga?favorit=1')->assertDontSee('86 Diamonds');
        $this->post('/favorit', ['sku' => 'ML86', 'save' => 0, 'user_id' => $owner->id]);
        $this->actingAs($owner)->get('/daftar-harga?favorit=1&q=ml86')->assertSee('86 Diamonds')->assertDontSee('172 Diamonds');

        $base = Product::where('sku', 'ML86')->firstOrFail();
        foreach (range(101, 151) as $i) {
            $copy = $base->replicate();
            $copy->sku = 'SAMPLE'.$i;
            $copy->name = $i.' Diamonds';
            $copy->save();
            DB::table('product_favorites')->insert(['user_id' => $owner->id, 'product_id' => $copy->id]);
        }
        $query = '?favorit=1&kategori=game&brand=Mobile%20Legends&q=sample';
        $this->get('/daftar-harga'.$query)->assertViewHas('products', fn ($items) => $items->count() === 50)->assertSee('51 produk ditemukan')->assertDontSee('SAMPLE151')
            ->assertSee('favorit=1')->assertSee('q=sample')->assertSee('page=2');
        $this->get('/daftar-harga'.$query.'&page=2')->assertSee('SAMPLE151')->assertDontSee('SAMPLE101');
        $this->get('/beli?brand=Mobile%20Legends&layanan=game')->assertViewHas('products', fn ($items) => count($items) === 48)
            ->assertViewHas('pages', fn ($pages) => $pages->total() === 53);
        $this->post('/favorit', ['sku' => 'ML86', 'save' => 0]);
        $this->get('/daftar-harga?favorit=1&q=ML86')->assertSee('Tidak ada favorit')->assertDontSee('86 Diamonds');
    }

    public function test_panel_checks_balance_availability_and_exact_price_again_at_checkout(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->get('/beli?sku=ML86')->assertSee('86 Diamonds');
        Queue::fake();
        $input = ['sku' => 'ML86', 'destination' => '001234', 'zone' => '1200', 'max_price' => 19500, 'ref_id' => 'WEB-REVIEW'];
        $this->post('/order', $input)->assertSessionHasErrors('h2h');
        DB::table('balances')->updateOrInsert(['user_id' => $member->id], ['amount' => 100000]);
        $this->post('/order', ['max_price' => 20000] + $input)->assertSessionHasErrors('h2h');
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->update(['is_blocked' => true]);
        $this->post('/order', $input)->assertSessionHasErrors('h2h');
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        Queue::assertNothingPushed();
    }

    public function test_reorder_only_prepares_a_private_review_and_requires_a_new_post(): void
    {
        $member = User::factory()->create();
        app(WalletService::class)->creditDeposit($member->id, 1, 100000);
        $input = ['sku' => 'ML86', 'destination' => '001234', 'zone' => '1200', 'max_price' => 19500, 'ref_id' => 'WEB-PREV'];
        $this->actingAs($member)->post('/order', $input)->assertRedirect('/riwayat');
        $order = Transaction::sole();
        $url = '/riwayat/'.$order->id.'/beli-lagi';
        $this->get('/riwayat')->assertSee($url)->assertDontSee('destination=001234');
        Queue::fake();
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound()->assertDontSee('001234');
        $this->actingAs($member);
        $order->product->price()->update(['price' => 20000]);
        $response = $this->get($url)->assertOk()->assertSee('Harga berubah')->assertSee('value="001234"', false)
            ->assertSee('value="1200"', false)->assertSee('Ya, bayar sekarang')->assertDontSee('WEB-PREV');
        preg_match('/name="ref_id" value="([^"]+)"/', $response->getContent(), $matches);
        $input['ref_id'] = $matches[1];
        $this->get($url)->assertOk();
        $this->from($url)->post('/order', $input)->assertSessionHasErrors('h2h');
        $input['max_price'] = 20000;
        $this->post('/order', ['destination' => '?'] + $input)->assertSessionHasErrors('destination');
        $this->assertDatabaseHas('balances', ['user_id' => $member->id, 'amount' => 80500]);
        $this->assertDatabaseCount('balance_mutations', 2);
        $this->assertDatabaseCount('transactions', 1);
        Queue::assertNothingPushed();

        $this->post('/order', $input)->assertRedirect('/riwayat');
        $this->post('/order', $input)->assertRedirect('/riwayat');
        $this->assertDatabaseCount('transactions', 2);
        Queue::assertPushed(ProcessTransaction::class, 1);
        $this->get('/riwayat/'.Transaction::latest('id')->first()->id.'/beli-lagi')->assertNotFound();
        $sandbox = $order->replicate();
        $sandbox->fill(['mode' => 'sandbox', 'ref_id' => 'DEMO-REVIEW', 'trx_id' => 'SKS'.Str::ulid()])->save();
        $this->get('/riwayat/'.$sandbox->id.'/beli-lagi')->assertNotFound()->assertDontSee('001234');

        $order->product->update(['status' => 'inactive']);
        $this->get($url)->assertSee('Produk tidak tersedia')->assertDontSee('001234');
        $this->post('/order', ['ref_id' => 'WEB-OFF'] + $input);
        $this->assertDatabaseCount('balance_mutations', 3);
    }
}
