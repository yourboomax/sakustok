<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FraudMonitor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FraudLogLinksTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '2001:db8::cafe';

    private const DAYS = ['from' => '2026-12-21', 'until' => '2026-12-22'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-21 17:02:03', 'UTC'));
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    /** Buka URL yang dirender Blade dan verifikasi seluruh parameter, termasuk saat melintasi tengah malam WIB. */
    private function follow(string $rule, string $source, array $filters): LengthAwarePaginator
    {
        $case = DB::table('fraud_alerts')->where('rule', $rule)->sole();
        $detail = route('admin.monitor.alerts.show', $case->id);
        $response = $this->actingAs($this->admin)->get($detail)->assertOk()
            ->assertSeeText(FraudMonitor::RULES[$rule][1])->assertDontSee('sensitive-');
        $this->assertSame(['id', 'rule', 'state', 'subject_type', 'subject_id', 'user_id', 'ip', 'last_seen_at'],
            array_keys((array) $response->viewData('scope')->alert));
        $expected = ['source' => $source, 'case' => $case->id, 'subject_id' => $case->subject_id, ...$filters];
        preg_match_all('/href="([^"]+)"/', $response->getContent(), $matches);
        foreach ($matches[1] as $href) {
            $url = html_entity_decode($href);
            if (! str_starts_with($url, route('admin.monitor.logs').'?')) {
                continue;
            }
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            if ($query == $expected) {
                $result = $this->get($url)->assertOk()->assertSee($detail)->assertDontSee('sensitive-');
                $this->assertTrue($result->headers->hasCacheControlDirective('no-store'));
                $logs = $result->viewData('logs');
                $this->assertStringNotContainsString('sensitive-', $logs->toJson());

                return $logs;
            }
        }
        $this->fail('Tautan log tidak ada untuk '.json_encode($expected));
    }

    public function test_only_verified_active_admin_can_follow_a_case_and_missing_or_inconsistent_sources_fail_closed(): void
    {
        DB::table('security_events')->insert(array_fill(0, 5, ['event' => 'login.failed', 'ip' => self::IP, 'created_at' => now()]));
        app(FraudMonitor::class)->scan();
        $case = DB::table('fraud_alerts')->sole();
        $detail = '/admin/monitoring/anti-fraud/'.$case->id;
        $log = '/admin/monitoring/log?case='.$case->id;
        foreach ([$detail, $log] as $url) {
            $this->get($url)->assertNotFound();
        }
        foreach ([User::factory()->create(), User::factory()->create(['role' => 'admin', 'status' => 'frozen'])] as $denied) {
            $this->actingAs($denied)->get($detail)->assertForbidden();
            $this->get($log)->assertForbidden();
        }
        $this->actingAs(User::factory()->unverified()->create(['role' => 'admin']));
        foreach ([$detail, $log] as $url) {
            $this->get($url)->assertRedirect(route('verification.notice'));
        }
        $this->actingAs($this->admin)->get('/admin/monitoring/anti-fraud')->assertOk()->assertSee($detail);
        $this->get('/admin/monitoring/anti-fraud/999999')->assertNotFound();
        $this->get($log.'&source=wallet')->assertNotFound();
        $this->get($log.'&subject_id=999999')->assertNotFound();
        $this->get($log.'&subject_id[]=1')->assertSessionHasErrors('subject_id');
        $row = DB::table('fraud_alerts')->where('id', $case->id);
        $row->update(['note' => 'sensitive-note', 'summary' => 'sensitive-summary', 'evidence' => '{"raw":"sensitive-data"}']);
        $this->get($detail)->assertOk()->assertDontSee('sensitive-')->assertDontSee($case->fingerprint)
            ->assertSeeText('21/12/2026 23:57:03 – 22/12/2026 00:02:03 WIB');
        $row->update(['ip' => null]);
        $this->get($detail)->assertNotFound();
        $this->get($log)->assertNotFound();
    }

    public function test_ip_rules_replay_only_relevant_events_in_the_original_five_minutes(): void
    {
        $event = ['ip' => self::IP, 'created_at' => now()->subMinutes(5), 'http_status' => 403];
        $rules = ['login' => 'login.failed', 'admin' => 'admin.denied', 'bot' => 'bot.blocked', 'callback' => 'callback.tripay'];
        foreach ($rules as $name) {
            DB::table('security_events')->insert(array_fill(0, 5, $event + ['event' => $name]));
        }
        DB::table('security_events')->insert([
            [...$event, 'event' => 'login.failed', 'ip' => '192.0.2.2'],
            [...$event, 'event' => 'login.failed', 'created_at' => now()->subSeconds(301)],
            [...$event, 'event' => 'callback.digiflazz', 'http_status' => 200],
            [...$event, 'event' => 'callback.digiflazz', 'created_at' => now()],
        ]);
        $this->assertSame(4, app(FraudMonitor::class)->scan());
        DB::table('security_events')->insert([...$event, 'event' => 'callback.tripay', 'created_at' => now()]);
        $this->travel(3)->days();
        DB::table('security_events')->insert([...$event, 'event' => 'login.failed', 'created_at' => now()]);
        $expected = ['ip' => self::IP, ...self::DAYS];
        foreach (['login', 'admin', 'bot'] as $rule) {
            $logs = $this->follow($rule, 'security', $expected);
            $this->assertSame(5, $logs->total());
            $this->assertSame([$rules[$rule]], $logs->pluck('event')->unique()->all());
        }
        $logs = $this->follow('callback', 'callbacks', $expected + ['http' => 403]);
        $this->assertSame(6, $logs->total());
        $this->assertSame(['callback.digiflazz', 'callback.tripay'], $logs->pluck('event')->unique()->all());
        $case = DB::table('fraud_alerts')->where('rule', 'login')->sole();
        $single = $this->follow('login', 'security', $expected + ['id' => $case->subject_id]);
        $this->assertSame([$case->subject_id], $single->pluck('id')->all());
        $this->get('/admin/monitoring/log?source=security&case='.$case->id.'&ip=192.0.2.2&from=2000-01-01')
            ->assertOk()->assertSee('value="'.self::IP.'"', false)->assertSeeText('5 catatan')->assertDontSee('192.0.2.2');
        DB::table('security_events')->where('ip', self::IP)->delete();
        $this->assertSame(0, $this->follow('login', 'security', $expected)->total());
    }

    public function test_api_links_survive_pagination_and_exclude_other_responses_and_payloads(): void
    {
        $row = ['method' => 'GET', 'path' => 'api/v1/products', 'ip' => self::IP, 'status_code' => 401,
            'duration_ms' => 7, 'request' => '{"key":"sensitive-request"}', 'response' => '{"raw":"sensitive-response"}', 'created_at' => now()];
        DB::table('api_logs')->insert(array_fill(0, 30, $row));
        DB::table('api_logs')->insert([
            [...$row, 'status_code' => 403], [...$row, 'status_code' => 500], [...$row, 'ip' => '192.0.2.1'],
        ]);
        app(FraudMonitor::class)->scan();
        $logs = $this->follow('api', 'api', ['ip' => self::IP, ...self::DAYS]);
        $this->assertSame(31, $logs->total());
        $this->assertSame(403, $logs->first()->status_code);
        $this->assertSame(['id', 'user_id', 'method', 'path', 'ip', 'status_code', 'duration_ms', 'occurred_at'],
            array_keys((array) $logs->first()));
        $page = $this->get($logs->nextPageUrl())->assertOk()->assertSeeText('Kasus anti-fraud #')->assertDontSee('sensitive-');
        $this->assertSame(1, $page->viewData('logs')->count());
    }

    public function test_order_windows_use_creation_time_and_match_the_destination_without_disclosing_it(): void
    {
        $users = User::factory()->count(3)->create();
        $orders = app(TransactionService::class);
        foreach ($users as $index => $user) {
            app(WalletService::class)->creditDeposit($user->id, 100 + $index, 200000);
            foreach (range(1, $index === 0 ? 10 : 1) as $i) {
                $order = $orders->create($user, ['sku' => 'FF70', 'ref_id' => 'ORDER-'.$i, 'destination' => '0012345678']);
            }
            if ($index === 1) {
                $order->update(['created_at' => now()->subMinutes(15)]);
                // Baris pembanding memiliki ID lebih kecil daripada pesanan terakhir yang terdeteksi.
                foreach ([
                    ['sku' => 'other'], ['destination' => '987654321'], ['zone' => 'sensitive-zone'],
                    ['environment' => 'testing'], ['mode' => 'sandbox'], ['created_at' => now()->subSeconds(901)],
                ] as $i => $change) {
                    $order->replicate()->forceFill(['trx_id' => 'OTHER-'.$i, 'ref_id' => 'OTHER-'.$i, ...$change])->save();
                }
            }
        }
        $this->assertSame(2, app(FraudMonitor::class)->scan());
        $this->travel(1)->day();
        $order->update(['message' => 'sensitive-message', 'sn' => 'sensitive-sn']);
        $burst = $this->follow('velocity', 'orders', ['user_id' => $users[0]->id, ...self::DAYS]);
        $this->assertSame(10, $burst->total());
        $shared = $this->follow('destination', 'orders', self::DAYS);
        $this->assertSame(12, $shared->total());
        $this->assertSame($order->id, $shared->first()->id);
        $this->assertSame(['id', 'user_id', 'trx_id', 'sku', 'price', 'status', 'mode', 'channel', 'occurred_at'],
            array_keys((array) $shared->first()));
        $this->assertStringNotContainsString('0012345678', $shared->toJson());
        Transaction::where('sku', 'FF70')->whereNull('zone')->update(['zone' => 'sensitive-same-zone']);
        $this->assertSame(12, $this->follow('destination', 'orders', self::DAYS)->total());
        Http::assertNothingSent();
    }

    public function test_conflict_filters_by_transaction_subject_instead_of_audit_row_id_and_hides_the_audit_body(): void
    {
        $audit = ['action' => 'transaction.conflict', 'subject_type' => 'transaction', 'subject_id' => 801,
            'before' => '{"key":"sensitive-before"}', 'after' => '{"key":"sensitive-after"}', 'created_at' => now()->subDay()];
        DB::table('audit_logs')->insert([
            $audit, [...$audit, 'action' => 'transaction.checked'], [...$audit, 'created_at' => now()->subDay()->subSecond()],
        ]);
        app(FraudMonitor::class)->scan();
        DB::table('audit_logs')->insert([...$audit, 'subject_id' => 802]);
        $logs = $this->follow('conflict', 'audit', self::DAYS);
        $this->assertSame(1, $logs->total());
        $this->assertSame(801, $logs->first()->subject_id);
        $this->assertNotSame(801, $logs->first()->id);
    }

    public function test_deposit_wallet_and_refund_links_follow_the_correct_account_and_reference_without_writes(): void
    {
        $user = User::factory()->create();
        $account = ['user_id' => $user->id];
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($user->id, 123, 20000);
        $wallet->creditDeposit(User::factory()->create()->id, 124, 20000);
        $deposit = $this->makeDeposit($account + ['merchant_ref' => 'REVIEW', 'gateway_ref' => 'sensitive-gateway', 'needs_review' => true]);
        $this->makeDeposit($account + ['merchant_ref' => 'OTHER']);
        $order = app(TransactionService::class)->create($user, ['sku' => 'FF70', 'ref_id' => 'REF', 'destination' => '123456']);
        Transaction::whereKey($order)->update(['status' => 'failed', 'finalized_at' => now()]);
        Balance::where($account)->increment('amount', 1);
        $this->journalFixture('update', fn () => DB::table('balance_mutations')->update(['note' => 'sensitive-ledger']));
        $this->assertSame(3, app(FraudMonitor::class)->scan());
        DB::enableQueryLog();
        $deposits = $this->follow('deposit', 'deposits', $account + ['id' => $deposit->id]);
        $this->assertSame([$deposit->id], $deposits->pluck('id')->all());
        $this->assertSame(2, $this->follow('wallet', 'wallet', $account)->total());
        $orders = $this->follow('refund', 'orders', $account + ['id' => $order->id]);
        $this->assertSame([$order->id], $orders->pluck('id')->all());
        $ledger = $this->follow('refund', 'wallet', $account);
        $this->assertSame(['purchase'], $ledger->pluck('type')->all());
        $this->assertSame($order->id, $ledger->first()->reference_id);
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|delete|update|replace|truncate)\b/i', $query['query']);
        }
        Http::assertNothingSent();
    }
}
