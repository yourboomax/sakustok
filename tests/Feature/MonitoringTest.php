<?php

namespace Tests\Feature;

use App\Actions\AdminPanel;
use App\Actions\OperationsMonitor;
use App\Models\Balance;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FraudMonitor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->member = User::factory()->create(['role' => 'member']);
    }

    public function test_scan_freshness_matches_hosting_cron_and_rejects_invalid_evidence(): void
    {
        $this->freezeSecond();
        foreach ([6 => false, 11 => true, -1 => true] as $age => $overdue) {
            DB::table('settings')->updateOrInsert(['key' => 'monitor_last_scan'], [
                'value' => now()->subMinutes($age)->toIso8601String(),
            ]);
            $this->assertSame($overdue, app(OperationsMonitor::class)->summary()['overdue']);
        }
        DB::table('settings')->where('key', 'monitor_last_scan')->update(['value' => 'broken']);
        $summary = app(OperationsMonitor::class)->summary();
        $this->assertTrue($summary['overdue']);
        $this->assertNull($summary['lastScan']);
        $this->assertNull(app(AdminPanel::class)->dashboard()['lastScan']);
    }

    public function test_all_logs_require_admin_and_never_show_payloads_or_exceptions(): void
    {
        $this->get('/admin/monitoring')->assertNotFound();
        $this->actingAs($this->member)->get('/admin/monitoring/log')->assertForbidden();
        $this->post('/admin/monitoring/scan')->assertForbidden();
        $this->get('/admin/monitoring/anti-fraud')->assertForbidden();
        $this->post('/admin/monitoring/anti-fraud/1', [])->assertForbidden();
        $this->assertDatabaseCount('fraud_alerts', 0);
        DB::table('failed_jobs')->insert([
            'uuid' => 'test-job-001', 'connection' => 'database', 'queue' => 'transactions',
            'payload' => 'sensitive-payload', 'exception' => 'sensitive-exception', 'failed_at' => now(),
        ]);
        $this->actingAs($this->admin)->get('/admin/monitoring')->assertOk()->assertSee('Pindai sekarang');
        foreach (array_keys(OperationsMonitor::SOURCES) as $source) {
            $this->get('/admin/monitoring/log?source='.$source)->assertOk()->assertSee('Sumber log')
                ->assertDontSee('sensitive-payload')->assertDontSee('sensitive-exception');
        }
        $this->get('/admin/monitoring/log?source=users')->assertSessionHasErrors('source');
        $this->post('/admin/monitoring/scan')->assertSessionHas('notice');
        $this->assertDatabaseHas('fraud_alerts', ['rule' => 'admin']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'monitor.scan']);
    }

    public function test_login_and_forged_callback_events_are_redacted_and_grouped(): void
    {
        foreach (range(1, 5) as $i) {
            $this->post('/login', ['email' => $this->member->email, 'password' => 'sensitive-password']);
        }
        $this->assertSame(5, DB::table('security_events')->where('event', 'login.failed')->count());
        foreach (range(1, 3) as $i) {
            $this->postJson('/api/callbacks/tripay', ['reference' => 'sensitive-callback'], ['X-Callback-Signature' => 'sensitive-signature'])->assertForbidden();
        }
        foreach (range(1, 10) as $i) {
            $this->get('/api/v1/products', ['X-API-Key' => 'sensitive-api-key'])->assertUnauthorized();
        }
        $this->assertDatabaseHas('security_events', ['event' => 'login.failed', 'ip' => '127.0.0.1']);
        $this->assertDatabaseHas('security_events', ['event' => 'callback.tripay', 'http_status' => 403]);
        $this->artisan('h2h:monitor')->assertSuccessful();
        $this->artisan('h2h:monitor')->assertSuccessful();
        $this->assertDatabaseCount('fraud_alerts', 3);
        foreach (['login', 'callback', 'api'] as $rule) {
            $this->assertDatabaseHas('fraud_alerts', ['rule' => $rule, 'state' => 'open']);
        }
        foreach (['security_events', 'fraud_alerts', 'api_logs'] as $table) {
            $this->assertStringNotContainsString('sensitive-', DB::table($table)->get()->toJson());
        }
        $this->actingAs($this->admin)->get('/admin/monitoring/log?source=callbacks&http=403&ip=127.0.0.1')
            ->assertOk()->assertSee('callback.tripay')->assertDontSee('login.failed');
        $this->get('/admin/monitoring/anti-fraud?rule=login')->assertOk()->assertSee('5 kejadian dalam 5 menit');
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_reviews_are_audited_stale_writes_rejected_and_new_evidence_reopens(): void
    {
        $monitor = app(FraudMonitor::class);
        $signal = ['event' => 'login.failed', 'ip' => '192.0.2.10', 'created_at' => now()];
        DB::table('security_events')->insert(array_fill(0, 4, $signal));
        $this->assertSame(0, $monitor->scan());
        DB::table('security_events')->insert($signal);
        $this->assertSame(1, $monitor->scan());
        $alert = DB::table('fraud_alerts')->first();
        $input = ['note' => 'IP bersama telah diperiksa', 'state' => 'dismissed', 'version' => FraudMonitor::version($alert)];
        $url = '/admin/monitoring/anti-fraud/'.$alert->id;
        $this->actingAs($this->admin)->post($url, [...$input, 'note' => ''])->assertSessionHasErrors('note');
        $this->post($url, $input)->assertSessionHas('notice');
        $this->post($url, [...$input, 'state' => 'open'])->assertSessionHasErrors('h2h');
        $monitor->scan();
        $this->assertDatabaseHas('fraud_alerts', ['state' => 'dismissed', 'reviewer_id' => $this->admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'fraud.reviewed', 'actor_id' => $this->admin->id]);
        $this->travel(1)->minutes();
        $monitor->scan();
        $this->assertDatabaseHas('fraud_alerts', ['state' => 'dismissed', 'reviewer_id' => $this->admin->id]);
        DB::table('security_events')->insert([...$signal, 'created_at' => now()]);
        $monitor->scan();
        $this->assertDatabaseHas('fraud_alerts', ['state' => 'open', 'reviewer_id' => null]);
        $this->assertDatabaseCount('fraud_alerts', 1);
        $this->travel(6)->minutes();
        $this->assertSame(0, $monitor->scan());
    }

    public function test_missing_refund_is_reported_and_never_credited_by_the_scan(): void
    {
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($this->member->id, 123, 20000);
        $order = app(TransactionService::class)->create($this->member, ['ref_id' => 'LEGACY-1', 'sku' => 'FF70', 'destination' => '123456']);
        Transaction::whereKey($order->id)->where('status', 'pending')->update(['status' => 'failed', 'finalized_at' => now()]);
        $this->assertSame(1, app(FraudMonitor::class)->scan());
        $this->assertDatabaseHas('fraud_alerts', ['rule' => 'refund', 'level' => 'critical', 'subject_id' => $order->id]);
        $this->assertSame(10500, $wallet->amount($this->member->id));
        $this->assertDatabaseMissing('balance_mutations', ['type' => 'refund']);
        $this->proposeTransactionAction($this->admin, $order->id, 'transaction.refund')->assertSessionHas('notice');
        $this->assertSame(10500, $wallet->amount($this->member->id));
        $this->approvePendingAs(User::factory()->create(['role' => 'admin']))->assertSessionHas('notice');
        $this->assertSame(0, app(FraudMonitor::class)->scan());
        $this->assertSame(20000, $wallet->amount($this->member->id));
    }

    public function test_recent_errors_link_filters_api_activity(): void
    {
        foreach ([[200, now()], [401, now()], [500, now()->subDays(2)]] as [$status, $date]) {
            DB::table('api_logs')->insert(['method' => 'GET', 'path' => 'example-'.$status, 'ip' => '192.0.2.1',
                'status_code' => $status, 'duration_ms' => 3, 'request' => '{}', 'response' => '{}', 'created_at' => $date]);
        }
        $this->actingAs($this->admin)->get('/admin/monitoring/log?source=api&errors=1&recent=1')->assertOk()
            ->assertSee('example-401')->assertDontSee('example-200')->assertDontSee('example-500');
    }

    public function test_financial_rules_mask_destination_exclude_sandbox_and_do_not_mutate_balances(): void
    {
        $wallet = app(WalletService::class);
        $orders = app(TransactionService::class);
        foreach ([$this->member, User::factory()->create(), User::factory()->create()] as $index => $user) {
            $wallet->creditDeposit($user->id, 100 + $index, 200000);
            foreach (range(1, $index === 0 ? 10 : 1) as $i) {
                $orders->create($user, ['sku' => 'FF70', 'ref_id' => 'ORDER-'.$i, 'destination' => '0012345678']);
            }
            $orders->create($user, ['sku' => 'DEV-SUCCESS', 'ref_id' => 'SANDBOX', 'destination' => '88776655'], 'sandbox');
        }
        Balance::where('user_id', $this->member->id)->increment('amount', 1);
        Deposit::create(['user_id' => $this->member->id, 'merchant_ref' => 'SAMPLE', 'amount' => 10000,
            'method' => 'QRIS', 'environment' => 'mock', 'needs_review' => true, 'expired_at' => now()]);
        DB::table('audit_logs')->insert(['action' => 'transaction.conflict', 'subject_type' => 'transaction', 'subject_id' => Transaction::first()->id, 'after' => '{}', 'created_at' => now()]);
        $before = Balance::sum('amount');
        $this->assertSame(5, app(FraudMonitor::class)->scan());
        foreach (['wallet', 'deposit', 'velocity', 'destination', 'conflict'] as $rule) {
            $this->assertDatabaseHas('fraud_alerts', ['rule' => $rule]);
        }
        $this->assertSame(1, DB::table('fraud_alerts')->where('rule', 'destination')->count());
        $this->actingAs($this->admin)->get('/admin/monitoring/anti-fraud')->assertOk()->assertSee('***78')
            ->assertDontSee('0012345678')->assertDontSee('88776655');
        $this->assertSame($before, Balance::sum('amount'));
        $this->assertFalse($this->member->refresh()->isFrozen());
        $this->assertSame(15, Transaction::where('status', 'pending')->count());
        $this->assertDatabaseMissing('balance_mutations', ['type' => 'refund']);
        Http::assertNothingSent();
    }
}
