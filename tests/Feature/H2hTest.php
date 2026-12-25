<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Jobs\ProcessTransaction;
use App\Models\ApiCredential;
use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\H2hException;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class H2hTest extends TestCase
{
    use RefreshDatabase;

    public function test_unbacked_adjustment_rolls_back_the_audit_record(): void
    {
        $this->fund();
        Balance::query()->update(['amount' => 20001]);
        $admin = User::factory()->create(['role' => 'admin']);
        try {
            $this->approvedAdjust($admin, $this->user, -100, 'Koreksi uji');
            $this->fail('Koreksi menggunakan saldo yang berbeda dari jurnal.');
        } catch (H2hException $error) {
            $this->assertSame(503, $error->http);
        }
        $this->assertSame(20001, Balance::sole()->amount);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'balance.adjusted']);
    }

    public function test_unbacked_cache_cannot_fund_an_order(): void
    {
        Balance::create(['user_id' => $this->user->id, 'amount' => 20000]);
        try {
            app(TransactionService::class)->create($this->user, $this->input);
            $this->fail('Saldo tanpa jurnal dibelanjakan.');
        } catch (H2hException $error) {
            $this->assertSame(503, $error->http);
        }
        $this->assertSame(20000, Balance::sole()->amount);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
        Queue::assertNothingPushed();
    }

    public function test_unbacked_credit_cannot_restart_a_missing_cache_at_zero(): void
    {
        $this->fund();
        Balance::query()->delete();
        try {
            app(WalletService::class)->creditDeposit($this->user->id, 901, 1000);
            $this->fail('Saldo lama diabaikan.');
        } catch (H2hException $error) {
            $this->assertSame(503, $error->http);
        }
        $this->assertDatabaseCount('balances', 0);
        $this->assertDatabaseCount('balance_mutations', 1);
    }

    public function test_unbacked_order_cannot_be_sent_after_refund(): void
    {
        $this->fund();
        $order = app(TransactionService::class)->create($this->user, $this->input);
        // Jurnal rusak: refund tercatat walaupun pesanan masih pending. Tidak dapat terjadi lewat WalletService.
        DB::table('balance_mutations')->insert(['user_id' => $this->user->id, 'type' => 'refund', 'amount' => $order->price, 'balance_after' => 0,
            'reference_type' => 'transaction', 'reference_id' => $order->id, 'created_at' => now(), 'updated_at' => now()]);
        app(TransactionProcessor::class)->process($order->id);
        $this->assertDatabaseCount('transaction_attempts', 0);
        $this->assertTrue($order->refresh()->needs_review);
        $this->assertSame('pending', $order->status);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_price_simulation_preserves_catalog_wallet_and_existing_order(): void
    {
        $this->fund();
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $product = Product::where('sku', 'ML86')->firstOrFail();
        $snapshot = function () use ($product, $order) {
            $this->actingAs($this->user)->get('/daftar-harga')->assertOk()
                ->assertSee(number_format($product->price->price, 0, ',', '.'));

            return [
                $this->api('products')->assertOk()->json('data'),
                $this->get('/integrasi/produk.csv')->assertOk()->streamedContent(),
                DB::table('product_prices')->orderBy('id')->get()->toJson(),
                $order->fresh()->getAttributes(),
                Balance::first()->amount, BalanceMutation::count(), Transaction::count(),
            ];
        };
        $before = $snapshot();
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.simulation', $product), [
                'modal' => 10000, 'biaya' => 100, 'minimum' => 0, 'kenaikan' => 500,
                'unit' => 'rupiah', 'member' => 300, 'reseller' => 100, 'vip' => 50,
            ])->assertOk()->assertSee('Tidak layak')->assertSee('Rugi')
            ->assertViewHas('result', fn ($result) => $result['minimum'] === $product->price->min_margin);
        $this->assertSame($before, $snapshot());
        Http::assertNothingSent();
    }

    public function test_overdue_unsent_orders_recover_once(): void
    {
        $this->fund();
        $processor = app(TransactionProcessor::class);
        ApiCredential::query()->update(['webhook_url' => 'https://example.org/hook']);
        foreach (['api', 'panel', 'admin'] as $path) {
            $order = app(TransactionService::class)->create($this->user, [...$this->input, 'ref_id' => $path], 'production', $path === 'panel' ? 'panel' : 'api');
            $order->update(['needs_review' => true]);
            $this->travelTo($order->created_at->addSeconds(901));
            if ($path === 'panel') {
                $processor->poll();
            } elseif ($path === 'admin') {
                app(\App\Services\AdminTransactionService::class)->handle(User::factory()->create(['role' => 'admin']), $order, 'check', 'Antrean macet', (string) \Illuminate\Support\Str::uuid());
            }
            $processor->process($order->id);
            $processor->poll();
            $this->assertSame('failed', $order->refresh()->status);
            $this->assertSame(20000, Balance::first()->amount);
            $this->assertDatabaseCount('transaction_attempts', 0);
        }
        $this->assertDatabaseCount('webhook_deliveries', 3);
        $this->assertSame(3, BalanceMutation::where('type', 'refund')->count());
        Http::assertNothingSent();
    }

    public function test_admin_checks_only_acknowledged_pending_reference(): void
    {
        $this->fund();
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->firstOrFail()->update(['buyer_sku_code' => 'TEST-PENDING']);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $processor = app(TransactionProcessor::class);
        $processor->process($order->id);
        $attempt = $order->attempts()->firstOrFail();
        $this->travel(16)->minutes();
        app(\App\Services\AdminTransactionService::class)->handle(User::factory()->create(['role' => 'admin']), $order, 'check', 'Periksa bukti', (string) \Illuminate\Support\Str::uuid());
        Queue::assertPushed(ProcessTransaction::class, fn ($job) => $job->checkAttemptId === $attempt->id);
        $processor->process($order->id, $attempt->id);
        $this->assertDatabaseCount('transaction_attempts', 1);
        $this->sendCallback([...$attempt->request, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'OK'])->assertOk();
        $processor->process($order->id, $attempt->id);
        $this->assertSame('success', $order->refresh()->status);
        $this->assertSame(500, Balance::first()->amount);
    }

    public function test_failure_cannot_refund_another_uncertain_attempt(): void
    {
        $this->fund();
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->firstOrFail()->update(['buyer_sku_code' => 'TEST-TIMEOUT']);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $processor = app(TransactionProcessor::class);
        $this->travelTo($order->created_at->addSeconds(899));
        $processor->process($order->id);
        $first = $order->attempts()->firstOrFail();
        $next = $first->replicate();
        $next->supplier_ref_id = 'S'.\Illuminate\Support\Str::ulid();
        $next->request = [...$first->request, 'ref_id' => $next->supplier_ref_id];
        $next->save();
        $this->travel(3)->seconds();
        $this->sendCallback([...$next->request, 'status' => 'Gagal', 'rc' => '02'])->assertOk();
        $processor->poll();
        $processor->process($order->id);
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame(500, Balance::first()->amount);
        $this->sendCallback([...$first->request, 'status' => 'Gagal', 'rc' => '02'])->assertOk();
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertSame(20000, Balance::first()->amount);
    }

    public function test_late_failure_after_uncertain_delivery(): void
    {
        $this->fund();
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->firstOrFail()->update(['buyer_sku_code' => 'TEST-TIMEOUT']);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $processor = app(TransactionProcessor::class);
        $this->travelTo($order->created_at->addMinutes(15));
        $processor->process($order->id);
        $data = [...$order->attempts()->firstOrFail()->request, 'status' => 'Gagal', 'rc' => '02'];
        $this->travel(2)->seconds();
        $processor->poll();
        $this->assertSame(500, Balance::first()->amount);
        $this->sendCallback($data)->assertOk();
        $this->sendCallback($data)->assertOk();
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertSame(20000, Balance::first()->amount);
    }

    private User $user;

    private array $keys;

    private array $input = ['ref_id' => 'INV-001', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->user = User::factory()->create();
        $this->keys = app(CredentialService::class)->issue($this->user, 'production', ['127.0.0.1'], null);
        config(['h2h.callback_secret' => 'test-only']);
    }

    private function api(string $path, ?array $body = null, array $headers = []): TestResponse
    {
        $raw = $body === null ? '' : json_encode($body);
        $time = (string) now()->timestamp;
        $server = [
            'HTTP_X_API_KEY' => $this->keys['key'], 'HTTP_X_TIMESTAMP' => $time,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.'.$raw, $this->keys['secret']),
            'CONTENT_TYPE' => 'application/json', ...$headers,
        ];

        return $this->call($body === null ? 'GET' : 'POST', '/api/v1/'.$path, [], [], [], $server, $raw);
    }

    private function fund(): void
    {
        app(WalletService::class)->creditDeposit($this->user->id, 1, 20000);
    }

    private function sendCallback(array $data, bool $valid = true): TestResponse
    {
        $body = json_encode(['data' => $data]);

        return $this->call('POST', '/api/callbacks/digiflazz', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => $valid ? 'sha1='.hash_hmac('sha1', $body, 'test-only') : 'invalid',
        ], $body);
    }

    public function test_authentication_time_ip_frozen_and_secrets(): void
    {
        $this->api('balance')->assertOk()->assertJsonPath('data.balance', 0);
        $this->api('balance', null, ['HTTP_X_SIGNATURE' => 'bad'])->assertUnauthorized()->assertJsonPath('code', '10');
        $this->api('balance', null, ['HTTP_X_TIMESTAMP' => (string) (now()->timestamp - 301)])->assertJsonPath('code', '11');
        $this->api('balance', null, ['REMOTE_ADDR' => '127.0.0.2'])->assertForbidden()->assertJsonPath('code', '12');
        $this->api('transactions?destination=123', $this->input)->assertUnprocessable();
        $this->user->forceFill(['status' => 'frozen'])->save();
        $this->api('products')->assertUnauthorized()->assertJsonPath('code', '13');
        $logs = DB::table('api_logs')->get()->toJson();
        $this->assertStringNotContainsString($this->keys['secret'], $logs);
        $this->assertStringNotContainsString($this->keys['key'], $logs);
        $this->assertNotSame($this->keys['secret'], DB::table('api_credentials')->value('secret'));
    }

    public function test_debit_idempotency_ownership_and_no_overdraft(): void
    {
        $this->fund();
        $this->api('transactions', [...$this->input, 'zone' => null])->assertJsonPath('code', '23');
        $this->api('transactions', [...$this->input, 'max_price' => 19000])->assertJsonPath('code', '22');
        $response = $this->api('transactions', $this->input)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->api('transactions', $this->input)->assertOk()->assertJsonPath('data.trx_id', $response->json('data.trx_id'));
        $this->api('transactions', [...$this->input, 'destination' => '98765'])->assertConflict()->assertJsonPath('code', '24');
        $this->api('transactions', [...$this->input, 'ref_id' => 'INV-002'])->assertJsonPath('code', '20');
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('balance_mutations', 2);
        $this->assertDatabaseHas('balance_mutations', ['amount' => -19500, 'balance_after' => 500]);
        Queue::assertPushed(ProcessTransaction::class, 1);
        $this->api('balance')->assertJsonPath('data.balance', 500);
        $this->keys = app(CredentialService::class)->issue(User::factory()->create(), 'production', ['127.0.0.1'], null);
        $this->api('transactions/INV-001')->assertNotFound();
    }

    public function test_success_and_rejected_change_are_normalized(): void
    {
        $this->fund();
        $this->api('transactions', $this->input)->assertOk();
        $order = Transaction::firstOrFail();
        $this->assertSame('pending', $order->status);
        app(TransactionProcessor::class)->process($order->id);
        app(TransactionProcessor::class)->process($order->id);
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
        $this->assertSame(500, Balance::first()->amount);
        $this->assertEquals(BalanceMutation::sum('amount'), Balance::first()->amount);
        $response = $this->api('transactions/INV-001')->assertJsonPath('data.status', 'success');
        foreach (['seller', 'tele', 'wa', 'cost', 'DEMO-ML86', '@demo'] as $private) {
            $response->assertDontSee($private);
        }
        $attempt = $order->attempts()->firstOrFail();
        $this->assertSame('@demo', $attempt->raw_response['tele']);
        $this->sendCallback([...$attempt->request, 'status' => 'Gagal', 'rc' => '02'])->assertOk();
        $this->assertTrue($order->refresh()->needs_review);
        $this->assertSame('success', $order->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.conflict']);
        $this->assertDatabaseMissing('balance_mutations', ['type' => 'refund']);
    }

    public function test_timeout_reuses_ref_signed_failure_only_refunds_once(): void
    {
        $this->fund();
        $seller = Product::where('sku', 'ML86')->firstOrFail()->sellers()->firstOrFail();
        $seller->update(['buyer_sku_code' => 'TEST-TIMEOUT']);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $processor = app(TransactionProcessor::class);
        $processor->process($order->id);
        $processor->process($order->id);
        $this->assertDatabaseCount('transaction_attempts', 1);
        $attempt = $order->attempts()->firstOrFail();
        $data = [...$attempt->request, 'status' => 'Gagal', 'rc' => '54'];
        $this->sendCallback($data, false)->assertForbidden();
        $this->sendCallback([...$data, 'rc' => '70'])->assertOk();
        $this->sendCallback([...$data, 'customer_no' => '123'])->assertOk();
        $this->assertSame('pending', $order->refresh()->status);
        $this->assertSame(500, Balance::first()->amount);
        $this->sendCallback($data)->assertOk();
        $this->sendCallback($data)->assertOk();
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
        $this->assertSame(1, BalanceMutation::where('type', 'refund')->count());
        $this->assertSame(20000, Balance::first()->amount);
        $this->assertEquals(BalanceMutation::sum('amount'), Balance::first()->amount);
    }

    public function test_seller_selection_ignores_sandbox_for_panel_orders(): void
    {
        $this->fund();
        $product = Product::where('sku', 'ML86')->sole();
        $seller = $product->sellers()->sole();
        $seller->update(['priority' => 2]);
        $product->sellers()->create(['supplier' => 'sandbox', 'buyer_sku_code' => 'WRONG', 'priority' => 1, 'cost' => 17000]);
        $order = app(TransactionService::class)->create($this->user, $this->input, 'production', 'panel');
        app(TransactionProcessor::class)->process($order->id);
        $attempt = $order->attempts()->sole();
        $this->assertSame($seller->buyer_sku_code, $attempt->request['buyer_sku_code']);
        $this->assertSame($seller->cost, $attempt->request['max_price']);
        $this->assertSame('success', $order->refresh()->status);
        $this->assertSame(500, Balance::sole()->amount);
    }

    public function test_seller_selection_refunds_once_when_only_sandbox_remains(): void
    {
        $this->fund();
        $product = Product::where('sku', 'ML86')->sole();
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $product->sellers()->update(['is_blocked' => true]);
        $product->sellers()->create(['supplier' => 'sandbox', 'buyer_sku_code' => 'WRONG', 'cost' => 17000]);
        foreach ([1, 2] as $run) {
            app(TransactionProcessor::class)->process($order->id);
        }
        $this->assertSame('failed', $order->refresh()->status);
        $this->assertDatabaseCount('transaction_attempts', 0);
        $this->assertSame([20000, -19500, 19500], BalanceMutation::orderBy('id')->pluck('amount')->all());
        $this->assertSame(20000, Balance::sole()->amount);
    }

    public function test_seller_selection_after_deleted_failed_seller(): void
    {
        $this->fund();
        $product = Product::where('sku', 'ML86')->sole();
        $seller = $product->sellers()->sole();
        $seller->update(['buyer_sku_code' => 'TEST-FAILED', 'priority' => 1]);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $processor = app(TransactionProcessor::class);
        $processor->process($order->id);
        $seller->delete();
        $this->assertNull($order->attempts()->sole()->supplier_product_id);
        $product->sellers()->create(['supplier' => 'sandbox', 'buyer_sku_code' => 'WRONG', 'priority' => 1, 'cost' => 17000]);
        $product->sellers()->create(['buyer_sku_code' => 'OVER', 'priority' => 2, 'cost' => $order->max_cost + 1]);
        $product->sellers()->create(['buyer_sku_code' => 'BACKUP', 'priority' => 3, 'cost' => $order->max_cost]);
        $processor->process($order->id);
        $this->assertSame('success', $order->refresh()->status);
        $this->assertSame('BACKUP', $order->attempts()->latest('id')->first()->request['buyer_sku_code']);
        $this->assertSame($order->max_cost, $order->cost);
        $this->assertSame([20000, -19500], BalanceMutation::orderBy('id')->pluck('amount')->all());
    }

    public function test_only_definitive_failure_can_change_seller_within_margin(): void
    {
        $this->fund();
        $product = Product::where('sku', 'ML86')->firstOrFail();
        $product->sellers()->firstOrFail()->update(['buyer_sku_code' => 'TEST-FAILED', 'priority' => 1]);
        $product->sellers()->create(['buyer_sku_code' => 'TOO-EXPENSIVE', 'priority' => 2, 'cost' => 19001]);
        $product->sellers()->create(['buyer_sku_code' => 'BACKUP', 'priority' => 3, 'cost' => 18500]);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        $processor = app(TransactionProcessor::class);
        $processor->process($order->id);
        $this->assertSame('pending', $order->refresh()->status);
        $processor->process($order->id);
        $this->assertSame('success', $order->refresh()->status);
        $this->assertSame(18500, $order->cost);
        $this->assertSame(2, $order->attempts()->distinct()->count('supplier_ref_id'));
        $this->assertSame(500, Balance::first()->amount);
    }

    public function test_sandbox_never_debits_and_poller_leaves_sandbox_orders_alone(): void
    {
        $this->keys = app(CredentialService::class)->issue($this->user, 'sandbox', [], null);
        $this->api('products')->assertOk()->assertJsonCount(4, 'data');
        $this->api('transactions', $this->input)->assertJsonPath('code', '21');
        $processor = app(TransactionProcessor::class);
        foreach (['success', 'failed', 'pending', 'timeout'] as $status) {
            $input = ['ref_id' => $status, 'sku' => 'TEST-'.strtoupper($status), 'destination' => '00123'];
            $this->api('transactions', $input)->assertOk();
            $order = Transaction::where('ref_id', $status)->firstOrFail();
            $processor->process($order->id);
            $processor->process($order->id);
            $this->api('transactions/'.$status)->assertJsonPath('data.status', $status === 'timeout' ? 'pending' : $status);
        }
        $this->travel(16)->minutes();
        $processor->poll();
        // Poller hanya memulihkan pesanan produksi. Skenario sandbox TEST-PENDING/TEST-TIMEOUT
        // tetap pending tanpa menambah antrean tinjauan admin.
        $this->assertEquals(0, Transaction::where('needs_review', true)->count());
        $this->assertEquals(2, Transaction::where('mode', 'sandbox')->where('status', 'pending')->count());
        $this->assertDatabaseCount('balance_mutations', 0);
        Http::assertNothingSent();
    }

    #[TestWith(['live', false])]
    #[TestWith(['testing', true])]
    public function test_production_balance_checks_database_mode_before_wallet_access(string $database, bool $testing): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => $testing]);
        DB::table('settings')->updateOrInsert(['key' => 'trading_mode'], ['value' => $database]);
        app(WalletService::class)->creditDeposit($this->user->id, 1, 50000);
        $ledger = fn () => [DB::table('balances')->get()->toJson(), DB::table('balance_mutations')->get()->toJson()];
        $before = $ledger();
        $this->api('balance')->assertOk()->assertJsonPath('data.balance', 50000);

        config(['h2h.testing' => ! $testing]);
        $this->api('products')->assertStatus(503);
        DB::enableQueryLog();
        $this->api('balance')->assertStatus(503)->assertJsonPath('code', '99')->assertJsonMissingPath('data');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertStringNotContainsString('balances', implode(' ', array_column($queries, 'query')));
        $this->api('transactions/INV-001')->assertStatus(503);
        $this->api('transactions', $this->input)->assertStatus(503);
        $this->api('check-id', array_diff_key($this->input, ['ref_id' => true]))->assertStatus(503);

        $this->keys = app(CredentialService::class)->issue($this->user, 'sandbox', [], null);
        $this->api('balance')->assertOk()->assertJsonPath('data.balance', 1000000);
        $this->assertSame($database, DB::table('settings')->where('key', 'trading_mode')->value('value'));
        $this->assertSame($before, $ledger());
        $this->assertDatabaseCount('transactions', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_api_does_not_read_or_replay_an_order_from_another_environment(): void
    {
        $this->fund();
        $order = app(TransactionService::class)->create($this->user, $this->input);
        DB::table('transactions')->where('id', $order->id)->update(['environment' => 'live']);
        $this->api('transactions/'.$order->ref_id)->assertNotFound();
        $this->api('transactions', $this->input)->assertStatus(409);
        $this->assertDatabaseCount('transactions', 1);
        DB::table('transactions')->where('id', $order->id)->update(['created_at' => now()->subHour()]);
        $this->assertSame(0, app(\App\Actions\OperationsMonitor::class)->summary()['stale']);
    }

    public function test_revocation_preserves_one_delivery_for_an_already_accepted_order(): void
    {
        $this->fund();
        Http::fake();
        $key = ApiCredential::first();
        $key->update(['webhook_url' => 'https://1.1.1.1/receive']);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        app(TransactionProcessor::class)->process($order->id);
        $id = DB::table('webhook_deliveries')->sole()->id;
        $key->update(['revoked_at' => now()]);
        $service = app(WebhookService::class);
        $service->deliver($id);
        $service->deliver($id);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('webhook_deliveries', 1);
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $id, 'outcome' => 'delivered']);
    }

    public function test_sandbox_finalization_never_queues_external_webhooks(): void
    {
        app(CredentialService::class)->issue($this->user, 'sandbox', [], 'https://1.1.1.1/receive');
        $order = app(TransactionService::class)->create($this->user, [
            'ref_id' => 'sandbox-only', 'sku' => 'TEST-SUCCESS', 'destination' => '00123',
        ], 'sandbox');
        app(TransactionProcessor::class)->process($order->id);
        $this->assertSame('success', $order->fresh()->status);
        Queue::assertNotPushed(DispatchMemberWebhook::class);
    }

    public function test_signed_webhook_uses_only_public_fields_and_retries(): void
    {
        $this->fund();
        ApiCredential::first()->update(['webhook_url' => 'https://1.1.1.1/receive']);
        Http::fake(['*' => Http::sequence()->pushStatus(503)->pushStatus(204)]);
        $order = app(TransactionService::class)->create($this->user, $this->input);
        app(TransactionProcessor::class)->process($order->id);
        Queue::assertPushed(DispatchMemberWebhook::class, 1);
        $service = app(WebhookService::class);
        $first = Queue::pushed(DispatchMemberWebhook::class)->sole()->deliveryId;
        $service->deliver($first);
        $this->travel(1)->minute();
        $second = DB::table('webhook_deliveries')->where('transaction_id', $order->id)->where('attempt', 2)->sole();
        $service->deliver($second->id);
        Http::assertSentCount(2);
        $this->assertNotEmpty($second->event_id);
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request->hasHeader('X-SakuStok-Event', 'transaction.updated'));
            $this->assertTrue($request->hasHeader('X-SakuStok-Event-Id', $second->event_id));
            $this->assertSame(json_encode(['data' => $order->refresh()->memberData()]), $request->body());
            $this->assertTrue($request->hasHeader('X-SakuStok-Signature', hash_hmac('sha256', $request->body(), $this->keys['secret'])));
        }
        Http::assertSent(fn (Request $request) => $request->hasHeader('X-SakuStok-Signature', hash_hmac('sha256', $request->body(), $this->keys['secret']))
            && ! str_contains($request->body(), 'cost') && $request['data']['status'] === 'success');
        $this->assertDatabaseHas('webhook_deliveries', ['attempt' => 2, 'http_status' => 204]);
    }

    public function test_adjustment_requires_active_admin_reason_and_audit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $checker = $this->approvedAdjust($admin, $this->user, 2000, 'Koreksi bukti transfer');
        // Pelaksana adalah pemeriksa; pengaju tercatat di audit yang sama.
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $checker->id, 'action' => 'balance.adjusted']);
        $this->assertSame($admin->id, json_decode(DB::table('audit_logs')->where('action', 'balance.adjusted')->value('after'), true)['maker_id']);
        $this->assertDatabaseHas('balance_mutations', ['type' => 'adjustment', 'balance_after' => 2000]);
        $this->expectException(H2hException::class);
        $this->approvedAdjust($admin, $this->user, 2000, ' ');
    }
}
