<?php

namespace Tests\Feature;

use App\Actions\MemberPanel;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminReconciliationService;
use App\Services\CatalogSyncService;
use App\Services\CredentialService;
use App\Services\FinancialReport;
use App\Services\H2hPricing;
use App\Services\LedgerInspection;
use App\Services\Suppliers\SocialOffer;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\FakesOmnisaku;
use Tests\TestCase;

final class SocialOrderTest extends TestCase
{
    use FakesOmnisaku, RefreshDatabase;

    private User $member;

    private array $items;

    private array $sent = [];

    private array $reply = [];

    private array $keys;

    private bool $timeout = false;

    private bool $lost = false;

    private const INPUT = ['sku' => 'SOC-7', 'destination' => 'contoh_akun', 'ref_id' => 'INV-7', 'quantity' => 333];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['h2h.driver' => 'omnisaku', 'h2h.testing' => false, 'h2h.shared_account' => false]);
        $this->prepareKeys(['orders' => true]);
        DB::table('settings')->updateOrInsert(['key' => 'trading_mode'], ['value' => 'live']);
        $this->member = User::factory()->create(['role' => 'member']);
        $this->keys = app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], null);
        $deposit = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'TEST-SOCIAL', 'status' => 'paid', 'amount' => 100000, 'paid_at' => now()]);
        app(WalletService::class)->creditDeposit($this->member->id, $deposit->id, 100000);
        $fields = [$this->field('target', 'Tujuan', null), $this->field('quantity', 'Jumlah', '^[0-9]+$')];
        $base = ['type' => 'sosmed', 'origin' => 'omnisaku', 'category' => 'instagram', 'product' => 'Instagram', 'region' => null,
            'available' => true, 'stock' => null, 'price_unit' => 'per_1000', 'unit_cost_idr' => 5001, 'min_qty' => 100, 'max_qty' => 10000,
            'nickname_check' => false, 'fields' => $fields, 'input_kind' => 'text', 'input_version' => hash('sha256', 'input')];
        $this->items = [
            ['variant_id' => 7, 'sku' => 'SOC-7', 'name' => 'Instagram Views [Fast]'] + $base,
            ['variant_id' => 8, 'sku' => 'SOC-8', 'name' => 'Instagram Comments', 'min_qty' => 2, 'fields' => [...$fields, $this->field('extra_data', 'comments', null)]] + $base,
            ['variant_id' => 9, 'sku' => 'SOC-9', 'name' => 'Instagram Reviews'] + $base,
        ];
        $this->partner(function ($endpoint, $body) {
            if ($endpoint === 'catalog') {
                return $this->catalog($body['type'] === 'sosmed' ? $this->items : []);
            }
            if ($endpoint === 'orders') {
                $this->sent = $body;
                if ($this->timeout) {
                    $this->timeout = false;

                    return null;
                }
            } elseif ($this->lost) {
                $this->lost = false;

                return [404, ['code' => 'not_found']];
            }
            $result = array_intersect_key($this->sent, array_flip(['reference', 'quantity', 'target', 'variant_id', 'sku', 'region']));

            return [200, ['data' => $this->reply + $result + ['ref_id' => 'P-1', 'type' => 'sosmed', 'target_zone' => null,
                'status' => 'success', 'total_cost_idr' => $this->sent['max_price'], 'refunded' => false, 'refunded_amount_idr' => 0, 'delivered_quantity' => null]]];
        });
        app(CatalogSyncService::class)->run();
    }

    private function order(array $data = []): Transaction
    {
        return app(TransactionService::class)->create($this->member, $data + self::INPUT);
    }

    private function runOrder(Transaction $order, array $reply = []): Transaction
    {
        $this->reply = $reply;
        app(TransactionProcessor::class)->process($order->id);

        return $order->refresh();
    }

    private function api(string $path, ?array $data = null): TestResponse
    {
        $body = $data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;

        return $this->call($data === null ? 'GET' : 'POST', '/api/v1/'.$path, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $this->keys['key'], 'HTTP_X_TIMESTAMP' => $timestamp,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, $this->keys['secret']),
        ], $body);
    }

    public function test_catalog_and_filters_keep_distinct_social_skus_and_hide_internal_fields(): void
    {
        $this->api('products')->assertOk()->assertJsonCount(0, 'data');
        $feed = $this->api('services')->assertOk()->assertHeader('ETag')->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.price_unit', 'per_1000')->assertJsonPath('meta.count', 2)->assertJsonPath('meta.full', true)
            ->assertJsonPath('data.0.service', 'views')->assertJsonPath('data.0.price', 5501)->assertJsonPath('data.0.max_qty', 10000)
            ->assertJsonPath('data.1.extra_data.type', 'comments')->assertJsonPath('data.1.extra_data.one_line_per_unit', true);
        $this->assertStringNotContainsString('omnisaku', strtolower($feed->getContent()));
        $this->assertStringNotContainsString('5001', $feed->getContent());
        $this->api('products/SOC-8')->assertOk()->assertJsonPath('data.min_qty', 2)->assertJsonPath('data.destination.format', 'social');
        $this->get('/katalog/sosial-media/instagram?tipe=views')->assertOk()->assertSee('SOC-7')->assertDontSee('SOC-8')->assertSeeText('Per 1.000')->assertDontSee('Rp5.501');
        $this->get('/harga?kategori=social&brand=Instagram&tipe=komentar')->assertOk()->assertSeeText('Isi komentar')->assertDontSee('SOC-7');
        $this->actingAs($this->member)->get('/daftar-harga?kategori=social&brand=Instagram&tipe=views')->assertOk()->assertSee('SOC-7')->assertDontSee('SOC-8')->assertSeeText('Rp5.501');
        $this->get('/beli?layanan=social&brand=Instagram&tipe=komentar')->assertOk()->assertSee('SOC-8')->assertDontSee('SOC-7')
            ->assertSee('name="quantity"', false)->assertSee('name="extra_data"', false)->assertSeeText('Jumlah pesanan');
        $this->get('/alat/kalkulator?sku=SOC-7&units=333&quantity=2')->assertOk()->assertViewHas('quote', fn ($quote) => $quote['spending'] === 3664)
            ->assertSee('Rp1.832')->assertSee('Rp5.501 / 1.000');
        $this->assertSame(0, Transaction::count());
    }

    public function test_panel_confirms_the_total_and_never_reprints_additional_text(): void
    {
        $input = ['sku' => 'SOC-8', 'quantity' => 2, 'extra_data' => "Isian rahasia pertama\nIsian rahasia kedua"] + self::INPUT;
        $this->actingAs($this->member)->post('/order', $input + ['max_price' => 5501])->assertSessionHasErrors();
        $this->assertSame(0, Transaction::count());
        $this->post('/order', $input + ['max_price' => 12])->assertRedirect();
        $order = $this->runOrder(Transaction::sole(), ['status' => 'partial', 'refunded_amount_idr' => 5, 'delivered_quantity' => 1]);
        $this->assertSame(['panel', 12, 11, 5], [$order->channel, $order->price, $order->cost, $order->refunded_amount]);
        $this->get('/riwayat/status?ids='.$order->id)->assertOk()->assertJsonPath('orders.0.delivered_quantity', 1)
            ->assertJsonPath('orders.0.refunded_amount', 5)->assertDontSee('Isian rahasia');
        $this->get('/riwayat')->assertOk()->assertSee('Rp7')->assertDontSee('Isian rahasia');
        $this->get('/riwayat/'.$order->id)->assertOk()->assertSeeText('Biaya bersih')->assertSeeText('Rp7')->assertDontSee('Isian rahasia');
        $this->get('/riwayat/'.$order->id.'/beli-lagi')->assertOk()->assertDontSee('Isian rahasia');
        $csv = $this->get('/riwayat/unduh')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Isian rahasia', $csv);
        $this->assertStringContainsString(',2,1,5', $csv);
        $this->api('mutations/search', ['type' => 'partial_refund'])->assertOk()->assertJsonPath('data.0.amount', 5);
    }

    public function test_failed_journal_write_rolls_back_status_evidence_and_partial_credit_together(): void
    {
        $order = $this->runOrder($this->order(), ['status' => 'partial', 'delivered_quantity' => 200]);
        $before = $order->evidence_count;
        $reject = true;
        BalanceMutation::creating(function ($entry) use (&$reject) {
            if ($reject && $entry->type === 'partial_refund') {
                throw new \RuntimeException('Jurnal tidak tersedia');
            }
        });
        $this->reply['refunded_amount_idr'] = 400;
        try {
            app(TransactionProcessor::class)->refreshPartnerOrder($this->sent['reference']);
            $this->fail('Kegagalan jurnal harus membatalkan seluruh perubahan.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Jurnal tidak tersedia', $e->getMessage());
        } finally {
            $reject = false;
        }
        $this->assertSame(['pending', 0, 0, $before], [$order->refresh()->status, $order->refunded_cost, $order->refunded_amount, $order->evidence_count]);
        $this->assertSame(98168, app(WalletService::class)->amount($this->member->id));
        $this->assertTrue(app(TransactionProcessor::class)->refreshPartnerOrder($this->sent['reference']));
        $this->assertSame(1, BalanceMutation::whereType('partial_refund')->count());
        $this->assertSame(98607, app(WalletService::class)->amount($this->member->id));
    }

    public function test_amount_is_priced_once_and_payload_is_bound_to_the_original_order(): void
    {
        $this->assertSame(2, Product::count());
        $this->assertSame(5001, Product::firstWhere('sku', 'SOC-7')->sellers()->sole()->cost);
        $this->api('transactions', self::INPUT + ['max_price' => 1832])->assertOk()->assertJsonPath('data.quantity', 333)->assertJsonPath('data.price', 1832);
        $o = $this->runOrder(Transaction::sole());
        $this->assertSame(['success', 1832, 1666, 1666, 333, 0], [$o->status, $o->price, $o->cost, $o->max_cost, $o->delivered_quantity, $o->refunded_amount]);
        $this->assertSame([333, 1666, $this->items[0]['input_version']], [$this->sent['quantity'], $this->sent['max_price'], $this->sent['input_version']]);
        $this->assertArrayNotHasKey('extra_data', $this->sent);
        $this->api('transactions', self::INPUT)->assertOk()->assertJsonPath('data.status', 'success');
        $this->api('transactions', ['quantity' => 334] + self::INPUT)->assertStatus(409)->assertJsonPath('code', '24');
        $this->assertSame(1, BalanceMutation::whereType('purchase')->count());
        $this->assertFalse(app(WalletService::class)->returnPartial($o, 400));
        $this->assertSame(98168, app(WalletService::class)->amount($this->member->id));
    }

    public function test_extra_data_remains_private_and_is_identical_when_retrying_after_timeout(): void
    {
        $extra = "Baris Satu\nBaris Dua";
        $input = ['sku' => 'SOC-8', 'extra_data' => " Baris Satu\r\n\r\nBaris Dua ", 'quantity' => 2] + self::INPUT;
        $this->api('transactions', $input)->assertOk()->assertJsonPath('data.price', 12)->assertDontSee('Baris');
        $o = Transaction::sole();
        $this->assertSame($extra, $o->extra_data);
        $this->assertStringNotContainsString('Baris', DB::table('transactions')->value('extra_data'));
        $this->assertStringNotContainsString('Baris', $o->toJson());
        $this->api('transactions', ['extra_data' => $extra] + $input)->assertOk();
        $this->api('transactions', ['extra_data' => 'lain'] + $input)->assertStatus(409);
        $this->timeout = true;
        $this->assertSame('pending', $this->runOrder($o)->status);
        $first = $this->sent;
        $this->lost = true;
        $this->runOrder($o, ['sn' => $extra, 'extra_data' => $extra]);
        $this->assertSame(['success', null, 2], [$o->status, $o->memberSn(), $this->endpoints()['orders']]);
        $this->assertSame($first, $this->sent);
        $this->assertSame($extra, $first['extra_data']);
        $this->assertStringNotContainsString('Baris', json_encode(DB::table('transaction_attempts')->get()));
        $this->assertStringNotContainsString('Baris', json_encode(DB::table('api_logs')->get()));
        $this->api('transactions/INV-7')->assertOk()->assertDontSee('Baris')->assertDontSee('extra_hash')->assertDontSee('refunded_cost');
        $this->assertSame(1, (new FinancialReport)->summary()['counts']['verified']);
    }

    #[TestWith([['quantity' => 99]])]
    #[TestWith([['quantity' => 10001]])]
    #[TestWith([['quantity' => null]])]
    #[TestWith([['quantity' => true]])]
    #[TestWith([['quantity' => '333.5']])]
    #[TestWith([['quantity' => 4294967296]])]
    #[TestWith([['extra_data' => 'tidak perlu']])]
    #[TestWith([['sku' => 'SOC-8', 'quantity' => 2, 'extra_data' => 'satu']])]
    #[TestWith([['max_price' => 1831]])]
    public function test_invalid_amounts_are_not_debited(array $change): void
    {
        $this->assertFalse($this->api('transactions', $change + self::INPUT)->json('success'));
        $this->assertSame(0, Transaction::count());
        $this->assertSame(1, BalanceMutation::count());
    }

    public function test_partial_waits_for_returned_cost_not_a_count_then_refunds_once(): void
    {
        $o = $this->runOrder($this->order(), ['status' => 'partial', 'delivered_quantity' => 200]);
        $this->assertSame(['pending', 200, 0], [$o->status, $o->delivered_quantity, $o->refunded_amount]);
        $this->assertFalse(app(WalletService::class)->returnPartial($o, 400));
        $this->runOrder($o, ['status' => 'partial', 'delivered_quantity' => 200, 'refunded_amount_idr' => 400]);
        $this->assertSame(['success', 400, 439, 200], [$o->status, $o->refunded_cost, $o->refunded_amount, $o->delivered_quantity]);
        $this->assertSame(98607, app(WalletService::class)->amount($this->member->id));
        $this->assertTrue(app(TransactionProcessor::class)->refreshPartnerOrder($this->sent['reference']));
        $this->assertFalse(app(WalletService::class)->returnPartial($o, 400));
        $this->assertSame(1, BalanceMutation::whereType('partial_refund')->count());
        $this->assertSame(0, BalanceMutation::whereType('refund')->count());
        $this->assertSame(1393, app(MemberPanel::class)->report($this->member, 'today')['totals']['spent']);
        $report = (new FinancialReport)->summary();
        $this->assertSame([1393, 1266, 127], [$report['verifiedRevenue'], $report['verifiedCost'], $report['verifiedProfit']]);
        app(AdminReconciliationService::class)->record(now('Asia/Jakarta')->toDateString());
        $this->assertSame(1266, (int) DB::table('reconciliations')->value('expected'));
        $this->assertSame(0, app(LedgerInspection::class)->counts()['referensi']);
        $this->api('transactions/INV-7')->assertOk()->assertJsonPath('data.refunded_amount', 439)->assertJsonPath('data.delivered_quantity', 200);
    }

    public function test_a_later_verified_return_and_conflicting_notifications_do_not_credit_twice(): void
    {
        $o = $this->runOrder($this->order());
        $this->reply = ['status' => 'partial', 'refunded_amount_idr' => 400];
        $check = fn () => app(TransactionProcessor::class)->refreshPartnerOrder($this->sent['reference']);
        $this->assertTrue($check());
        $this->assertTrue($check());
        $this->assertSame(['success', 439, null], [$o->refresh()->status, $o->refunded_amount, $o->delivered_quantity]);
        $this->assertSame(127, (new FinancialReport)->summary()['verifiedProfit']);
        $this->reply['refunded_amount_idr'] = 600;
        $this->assertTrue($check());
        $this->assertTrue($o->refresh()->needs_review);
        $this->assertSame(439, $o->refunded_amount);
        $this->assertSame(1, BalanceMutation::whereType('partial_refund')->count());
        $this->assertSame(1, $this->endpoints()['orders']);
    }

    #[TestWith([['status' => 'partial', 'refunded_amount_idr' => -1]])]
    #[TestWith([['status' => 'partial', 'refunded_amount_idr' => 1666]])]
    #[TestWith([['status' => 'partial', 'refunded_amount_idr' => 200, 'refunded' => true]])]
    #[TestWith([['status' => 'success', 'refunded_amount_idr' => 200]])]
    #[TestWith([['status' => 'partial', 'refunded_amount_idr' => 200, 'quantity' => 334]])]
    #[TestWith([['status' => 'partial', 'refunded_amount_idr' => 200, 'delivered_quantity' => 334]])]
    #[TestWith([['status' => 'failed', 'refunded_amount_idr' => 100, 'refunded' => true]])]
    public function test_inconsistent_evidence_never_credits_the_wallet(array $reply): void
    {
        $o = $this->runOrder($this->order(), $reply);
        $this->assertSame(['pending', 0, 98168], [$o->status, $o->refunded_amount, app(WalletService::class)->amount($this->member->id)]);
        $this->assertSame(2, BalanceMutation::count());
    }

    public function test_full_return_refunds_the_entire_member_price_once(): void
    {
        $o = $this->runOrder($this->order(), ['status' => 'failed', 'refunded_amount_idr' => 1666, 'refunded' => true]);
        $this->runOrder($o);
        $this->runOrder($o);
        $this->assertSame(['failed', 100000, 1, 1832], [$o->status, app(WalletService::class)->amount($this->member->id), $this->endpoints()['orders'], $o->memberData()['refunded_amount']]);
    }

    public function test_changed_terms_or_unit_ceiling_cancel_before_sending(): void
    {
        $o = $this->order();
        $this->items[0]['input_version'] = hash('sha256', 'baru');
        app(CatalogSyncService::class)->run();
        $this->assertSame('failed', $this->runOrder($o)->status);
        $o = $this->order(['ref_id' => 'B', 'quantity' => 100]);
        Product::firstWhere('sku', 'SOC-7')->sellers()->update(['cost' => 5002]);
        $this->assertSame('failed', $this->runOrder($o)->status);
        $this->assertSame([], $this->sent);
        $this->assertSame(100000, app(WalletService::class)->amount($this->member->id));
    }

    public function test_blocked_services_are_not_sold_and_large_amounts_are_exact(): void
    {
        foreach (['Reviews', 'Negative reactions', 'Baca deskripsi', 'Hubungi reseller', 'Mass DM'] as $name) {
            $this->assertFalse(SocialOffer::from(['name' => $name] + $this->items[0])['buyer_product_status']);
        }
        $this->assertSame(42_949_672_950_000_000, H2hPricing::line(10_000_000_000, 4294967295));
        $this->assertSame(9_999_999_998, H2hPricing::share(10_000_000_000, 9_999_999_998, 9_999_999_999));
        $this->assertSame(1, H2hPricing::line(1, 1));
    }
}
