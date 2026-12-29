<?php

namespace Tests\Feature;

use App\Actions\OperationsMonitor;
use App\Jobs\ApplyMargin;
use App\Models\Product;
use App\Models\User;
use App\Services\CatalogRepricer;
use App\Services\CatalogSyncService;
use App\Services\H2hPricing;
use App\Services\TransactionService;
use App\Services\WalletService;
use App\Support\AuditLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AdminMarginTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
        // Contoh yang dilaporkan pemilik: modal Rp14.000 dijual Rp14.500 karena batas Rp500.
        $this->product()->sellers()->update(['cost' => 14000]);
        $this->product()->price()->update(['price' => 14500, 'min_margin' => 500]);
    }

    private function product(string $sku = 'FF70'): Product
    {
        return Product::with(['price', 'sellers'])->where('sku', $sku)->sole();
    }

    private function prices(string $sku = 'FF70'): array
    {
        return array_values($this->product($sku)->price->only(['price', 'special_price', 'min_margin', 'markup_bps', 'special_bps']));
    }

    private function save(array $input = []): void
    {
        $this->actingAs($this->admin)->post(route('admin.pricing.brand'), $input + ['brand' => '*', 'basic' => '3', 'special' => '2', 'password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('admin.pricing.index');
    }

    public function test_percentage_is_raw_and_old_prices_stay_until_a_margin_is_saved(): void
    {
        $before = $this->prices();
        $this->artisan('h2h:sync')->assertSuccessful();
        $this->assertSame($before[2], $this->prices()[2]);
        $this->assertNull($this->prices()[1]);

        $this->product()->sellers()->update(['cost' => 14000]);
        $this->save();
        $this->assertSame([14420, 14280, 0, 300, 200], $this->prices());
        // Tanpa pembulatan ke Rp500 dan tetap layak dijual pada modal yang sama.
        $this->assertSame(14000, H2hPricing::ceiling(14420, 0, 300));
        $member = User::factory()->create();
        app(WalletService::class)->creditDeposit($member->id, 1, 50000);
        $order = app(TransactionService::class)->create($member, ['ref_id' => 'M-1', 'sku' => 'FF70', 'destination' => '12345678'], 'production', 'panel');
        $this->assertSame([14420, 14000], [$order->price, $order->cost]);
        $this->assertSame(35580, app(WalletService::class)->amount($member->id));
        $this->assertDatabaseHas('catalog_changes', ['product_id' => $this->product()->id, 'previous_price' => 9500, 'price' => 14420, 'special_price' => 14280]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pricing.brand_updated', 'actor_id' => $this->admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'pricing.applied']);
    }

    public function test_brand_margin_wins_and_removal_needs_a_default(): void
    {
        $this->save(['brand' => 'Free Fire', 'basic' => '2,25', 'special' => '1']);
        $this->assertSame([14315, 14140, 0, 225, 100], $this->prices());
        $this->assertSame(500, $this->prices('ML86')[2]);
        $remove = ['brand' => 'free fire', 'password' => 'password'];
        $this->post(route('admin.pricing.remove'), $remove)->assertSessionHasErrors('h2h');
        $this->assertSame(225, $this->prices()[3]);

        $this->save(['basic' => '5', 'special' => '4']);
        $this->assertSame(225, $this->prices()[3]);
        $this->assertSame(500, $this->prices('ML86')[3]);
        $this->post(route('admin.pricing.remove'), ['password' => 'salah'] + $remove)->assertSessionHasErrors('password');
        $this->post(route('admin.pricing.remove'), $remove)->assertSessionHas('notice');
        $this->assertSame([14700, 14560, 0, 500, 400], $this->prices());
        $this->assertDatabaseHas('audit_logs', ['action' => 'pricing.brand_removed']);
        $this->post(route('admin.pricing.remove'), ['brand' => '*', 'password' => 'password'])->assertSessionHasErrors('h2h');
    }

    public function test_locked_prices_are_untouched_and_renamed_brands_never_fall_to_cost(): void
    {
        $this->product('ML86')->update(['locked' => true]);
        $locked = $this->prices('ML86');
        $this->save(['brand' => 'Free Fire']);
        $this->product()->update(['brand' => 'Merek Baru']);
        app(CatalogSyncService::class)->run();
        [$price, , $minimum, $basic] = $this->prices();
        $cost = $this->product()->sellers->sole()->cost;
        $this->assertSame([H2hPricing::price($cost, 0, 300), 0, 300], [$price, $minimum, $basic]);
        $this->save();
        $this->assertSame($locked, $this->prices('ML86'));
    }

    public function test_preview_shows_real_prices_without_saving(): void
    {
        $this->actingAs($this->admin)->get(route('admin.pricing.index'))->assertOk()->assertSee('SKU tanpa persentase')->assertSee('Belum diatur');
        $page = $this->post(route('admin.pricing.preview'), ['brand' => 'free fire', 'basic' => '3', 'special' => '0'])->assertOk()
            ->assertSee('Harga baru untuk Free Fire')->assertSee('Rp14.420')->assertSee('dari Rp14.500')->assertSee('tanpa laba');
        $this->assertSame([1, 0], [$page->viewData('preview')['auto'], $page->viewData('preview')['locked']]);
        $this->assertDatabaseMissing('h2h_brand_markups', ['environment' => 'mock']);
        $this->assertSame(14500, $this->prices()[0]);
        foreach ([['basic' => '2', 'special' => '3'], ['basic' => '101', 'special' => '1'], ['basic' => '1,234', 'special' => '1'], ['basic' => '-1', 'special' => '0']] as $rates) {
            foreach (['preview', 'brand'] as $route) {
                $this->post(route('admin.pricing.'.$route), $rates + ['brand' => '*', 'password' => 'password'])->assertSessionHasErrors();
            }
        }
        $this->get(route('admin.pricing.preview'))->assertRedirectToRoute('admin.pricing.index');
        $this->get(route('admin.pricing.index', ['brand' => 'merek lama']))->assertOk()->assertViewHas('selected', '*');
        $this->post(route('admin.pricing.preview'), ['brand' => 'tidak ada', 'basic' => '3', 'special' => '2'])->assertSessionHasErrors('h2h');
        $this->post(route('admin.pricing.brand'), ['brand' => '*', 'basic' => '3', 'special' => '2', 'password' => 'salah'])->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('h2h_brand_markups', ['environment' => 'mock']);
        $this->actingAs(User::factory()->create())->get(route('admin.pricing.index'))->assertForbidden();
        $this->post(route('admin.pricing.brand'), ['brand' => '*', 'basic' => '0', 'special' => '0', 'password' => 'password'])->assertForbidden();
    }

    public function test_large_catalogs_are_applied_in_slices_behind_the_sync_lock(): void
    {
        Queue::fake();
        app(H2hPricing::class)->configure($this->admin, '*', '3', '2');
        $lock = Cache::lock(CatalogSyncService::LOCK, 60);
        $this->assertTrue($lock->get());
        (new ApplyMargin('*'))->handle(app(CatalogRepricer::class));
        $this->assertSame(500, $this->prices()[2]);
        $lock->release();

        $first = app(CatalogRepricer::class)->run('*', 0, 0);
        $this->assertNotNull($first['next']);
        $this->assertNull(app(CatalogRepricer::class)->run('*', $first['next'])['next']);
        $this->assertSame([14420, 14280, 0, 300, 200], $this->prices());
        $this->assertSame(0, app(CatalogRepricer::class)->run('*')['changed']);
    }

    public function test_manual_price_only_needs_to_cover_cost_and_unlocking_restores_automatic_pricing(): void
    {
        $product = $this->product();
        $input = ['name' => $product->name, 'brand' => $product->brand, 'category_id' => $product->category_id, 'needs_zone' => 0, 'status' => 'active'];
        $url = route('admin.products.save', $product);
        $this->actingAs($this->admin)->post($url, $input + ['price' => 13999, 'locked' => 1])->assertSessionHasErrors('h2h');
        $this->post($url, $input + ['price' => 14100, 'locked' => 1])->assertSessionHas('notice');
        $this->assertSame([14100, null, 0, 0, 0], $this->prices());
        $this->post($url, $input + ['price' => 14500, 'locked' => 0])->assertSessionHas('notice');
        $this->assertSame(500, $this->prices()[2]);
        $this->get(route('admin.products.show', $product))->assertOk()->assertDontSee('Margin minimum')->assertDontSee('Tambah seller')
            ->assertSee('Persentase margin merek ini belum diatur');
        // Dengan persentase, harga otomatis langsung dihitung dan angka lama di formulir diabaikan.
        $this->save();
        $this->post($url, $input + ['price' => 99999, 'locked' => 0])->assertSessionHas('notice');
        $this->assertSame([14420, 14280, 0, 300, 200], $this->prices());
    }

    public function test_settings_save_without_the_removed_margin_field(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'default_margin'], ['value' => '700']);
        $this->actingAs($this->admin)->get(route('admin.settings'))->assertOk()->assertDontSee('name="default_margin"', false)->assertSee(route('admin.pricing.index'));
        $this->post(route('admin.configure'), ['min_deposit' => 25000, 'password' => 'password'])->assertSessionHas('notice');
        $this->assertDatabaseHas('settings', ['key' => 'default_margin', 'value' => '700']);
        $this->assertDatabaseHas('settings', ['key' => 'min_deposit', 'value' => '25000']);
    }

    public function test_every_log_source_is_listed_once_and_exports_are_recorded(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(OperationsMonitor::SOURCES), array_merge(...array_values(OperationsMonitor::GROUPS)));
        $this->save();
        $this->get(route('admin.monitor.logs', ['source' => 'prices']))->assertOk()->assertSee('Rp14.420')->assertSee('Buka produk');
        $this->get(route('admin.transactions.export', ['status' => 'success']))->assertOk()->assertDownload();
        $this->get(route('admin.deposits.export', ['status' => 'paid']))->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.exported', 'actor_id' => $this->admin->id]);
        $this->assertSame(['status' => 'paid'], json_decode(DB::table('audit_logs')->where('action', 'deposit.exported')->sole()->after, true));
        $this->get(route('admin.transactions.export', ['q' => '081234567890']))->assertOk();
        $this->assertSame(['searched' => true], json_decode(DB::table('audit_logs')->where('action', 'transaction.exported')->latest('id')->first()->after, true));
        $this->get(route('admin.audit', ['group' => 'produk']))->assertOk()->assertSee('Margin diubah')->assertDontSee('Data deposit diunduh');
        $this->get(route('admin.audit', ['q' => 'diunduh']))->assertOk()->assertSee('Data deposit diunduh')->assertDontSee('Harga diperbarui sesuai margin');
        $this->assertSame(['status' => ['Aktif', 'Dibekukan']], AuditLabel::changes('{"id":1,"status":"active"}', '{"status":"frozen"}'));
        $this->assertSame(['brand' => [null, 'Semua produk'], 'basic_bps' => ['3%', '2,25%']], AuditLabel::changes('{"brand":"*","basic_bps":300}', '{"brand":"*","basic_bps":225}'));
        $this->assertSame(['brand' => [null, 'free fire'], 'basic_bps' => ['3%', null]], AuditLabel::changes('{"brand":"free fire","basic_bps":300}', '{"brand":"free fire"}'));
    }

    public function test_transaction_csv_contains_every_filtered_row_not_just_the_first_page(): void
    {
        $member = User::factory()->create();
        $row = ['user_id' => $member->id, 'product_id' => $this->product()->id, 'sku' => 'FF70', 'destination' => '=1+1', 'price' => 14500, 'cost' => 14000,
            'max_cost' => 14000, 'mode' => 'production', 'environment' => 'mock', 'created_at' => now(), 'updated_at' => now()];
        foreach (range(1, 45) as $i) {
            DB::table('transactions')->insert($row + ['trx_id' => 'T-'.$i, 'ref_id' => 'R-'.$i, 'status' => $i % 3 ? 'success' : 'failed']);
        }
        $this->actingAs($this->admin);
        $rows = fn (array $filters) => explode("\n", trim($this->get(route('admin.transactions.export', $filters))->assertOk()->streamedContent()));
        $all = $rows([]);
        $this->assertCount(46, $all);
        $this->assertStringContainsString('T-45,', $all[1]);
        $this->assertStringContainsString("'=1+1", $all[1]);
        $this->assertCount(31, $rows(['status' => 'success']));
        $this->assertCount(16, $rows(['status' => 'failed']));
        $this->assertCount(20, $this->get(route('admin.transactions.index'))->assertOk()->viewData('orders'));
    }

    public function test_sidebar_counts_come_from_the_live_feed(): void
    {
        DB::table('member_tickets')->insert(['request_id' => fake()->uuid(), 'user_id' => User::factory()->create()->id, 'topic' => 'other',
            'subject' => 'Isi pribadi', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin)->getJson(route('admin.notifications.index'))->assertOk()
            ->assertJsonPath('todo', ['tickets' => 1, 'approvals' => 0, 'fraud' => 0, 'deposits' => 0])->assertDontSee('Isi pribadi');
        $this->get(route('admin.index'))->assertOk()->assertViewHas('waitingTickets', 1)->assertViewHas('trend', fn ($days) => count($days) === 14)
            ->assertSee('Perlu tindakan')->assertSee('Pesanan 14 hari terakhir')->assertSeeInOrder(['Daftar produk', 'Atur margin', 'Kategori', 'Seller', 'Arsip produk']);
    }
}
