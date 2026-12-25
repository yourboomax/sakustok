<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Models\ApiCredential;
use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use App\Services\WebhookService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\RaceTestCase;

class WebhookRaceTest extends RaceTestCase
{
    protected const WEBHOOK_QUEUE = true;

    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->startOfSecond());
        $this->seed();
        $this->race->verify();
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'production', [], 'https://1.1.1.1/receive');
        app(WalletService::class)->creditDeposit($user->id, 1, 20000);
        $order = app(TransactionService::class)->create($user, [
            'ref_id' => 'WEB-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ]);
        app(TransactionProcessor::class)->process($order->id);
        $this->id = DB::table('webhook_deliveries')->sole()->id;
    }

    private function worker(int $seconds, int $status, ?string $stop = null): array
    {
        $process = new Process([PHP_BINARY, base_path('tests/webhook-worker.php')], base_path(), ['APP_ENV' => 'testing']);
        $process->setInput(json_encode([$this->race->target(), now()->timestamp + $seconds, $status, $stop], JSON_THROW_ON_ERROR));
        $process->setTimeout(20)->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    #[TestWith([91, 200, 200])]
    #[TestWith([91, 200, 503])]
    #[TestWith([91, 503, 200])]
    #[TestWith([0, 200, 503])]
    #[TestWith([0, 503, 200])]
    public function test_concurrent_transport(int $seconds, int $a, int $b): void
    {
        if (! $seconds) {
            $this->race->verify();
            DispatchMemberWebhook::dispatch($this->id)->onQueue('webhooks');
        }
        $job = $this->race->popWebhook();
        $posts = 0;
        Http::fake(function () use ($seconds, $a, $b, $job, &$posts) {
            $this->assertSame(0, DB::transactionLevel());
            if ($posts > 0) {
                $posts++;

                return Http::response('', 200);
            }
            $posts++;
            [$id, $attempts, $other] = $this->worker($seconds, $b);
            $this->assertSame((bool) $seconds, $job->getJobId() == $id);
            $this->assertSame($seconds ? 2 : 1, $attempts);
            $posts += $other;

            return Http::response('', $a);
        });
        $job->fire();
        app(WebhookService::class)->deliver($this->id);
        $this->travel(3)->minutes();
        if ($retry = $this->race->popWebhook()) {
            $retry->fire();
        }
        $this->assertSame([$a === 200 ? 1 : 2, $a === 200 ? [200] : [503, 200]], [
            $posts, DB::table('webhook_deliveries')->orderBy('attempt')->pluck('http_status')->all(),
        ]);
        $this->assertSame(500, Balance::sole()->amount);
        $this->assertSame(1, BalanceMutation::where('type', 'purchase')->count());
    }

    public function test_refuses_a_different_physical_database_before_pop(): void
    {
        $db = DB::connection();
        $original = $db->getPdo();
        $before = DB::table('jobs')->get()->toJson();
        try {
            // Nama koneksi dan konfigurasi tetap A, tetapi PDO mengarah ke memori kosong.
            $db->setPdo(new PDO('sqlite::memory:'));
            $this->race->popWebhook();
            $this->fail('PDO lain diterima');
        } catch (RuntimeException $error) {
            $this->assertSame('Identitas database uji tidak cocok.', $error->getMessage());
        } finally {
            $db->setPdo($original);
        }
        $this->assertSame($before, DB::table('jobs')->get()->toJson());
    }

    public function test_refuses_a_changed_queue_table_before_pop(): void
    {
        $before = DB::table('jobs')->get()->toJson();
        try {
            config(['queue.connections.database.table' => 'sentinel_jobs']);
            $this->race->popWebhook();
            $this->fail('Tabel lain diterima');
        } catch (RuntimeException $error) {
            $this->assertSame('Konfigurasi antrean uji tidak cocok.', $error->getMessage());
        } finally {
            config(['queue.connections.database.table' => 'jobs']);
        }
        $this->assertSame($before, DB::table('jobs')->get()->toJson());
    }

    public function test_operator_can_requeue_a_due_delivery_without_a_job(): void
    {
        $this->race->popWebhook()->delete();
        $this->assertNull($this->race->popWebhook());
        $id = DB::table('webhook_deliveries')->whereNull('claim_token')->where('next_retry_at', '<=', now())->sole()->id;
        $this->race->verify();
        $jobId = Bus::dispatch((new DispatchMemberWebhook($id))->onQueue('webhooks'));
        $this->assertDatabaseHas('jobs', ['id' => $jobId, 'queue' => 'webhooks', 'attempts' => 0, 'reserved_at' => null]);

        Http::fake(fn () => Http::response('', 204));
        $this->race->popWebhook()->fire();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $id, 'http_status' => 204]);
        $this->actingAs(User::where('role', 'member')->sole())->get('/integrasi')->assertOk()->assertSeeText('HTTP 204');
    }

    public function test_recovery_during_active_post_is_denied_and_audited(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Http::fake(function () use ($admin) {
            $row = DB::table('webhook_deliveries')->sole();
            $this->artisan('webhooks:recover', ['id' => $row->id, 'token' => $row->claim_token,
                '--actor' => $admin->id, '--sender-stopped' => true, '--retry-unknown' => true])
                ->expectsQuestion('Kode autentikator admin', $this->otp($admin))->assertFailed();
            $this->assertNull($admin->refresh()->two_factor_last_step);
            $this->assertDatabaseHas('audit_logs', ['action' => 'webhook.recovery_denied', 'actor_id' => null]);

            return Http::response('', 200);
        });
        $this->race->popWebhook()->fire();
        $this->assertDatabaseCount('webhook_deliveries', 1);
        $this->assertDatabaseHas('webhook_deliveries', ['outcome' => 'delivered']);
    }

    public function test_serial_control(): void
    {
        Http::fake(fn () => Http::response('', 200));
        $this->race->popWebhook()->fire();
        app(WebhookService::class)->deliver($this->id);
        Http::assertSentCount(1);
    }

    #[TestWith(['before', false])]
    #[TestWith(['after', false])]
    #[TestWith(['after', true])]
    public function test_interrupted_sender(string $stop, bool $received): void
    {
        [, , $posts] = $this->worker(0, 200, $stop);
        $sent = $stop === 'after';
        $this->assertSame((int) $sent, $posts);
        $row = DB::table('webhook_deliveries')->sole();
        $this->assertNotNull($row->claim_token);
        $this->assertSame($sent, $row->post_started_at !== null);
        $this->assertNull($row->http_status);
        $this->assertNull($row->delivered_at);
        $this->assertSame(0, $this->worker(901, 503)[2]);
        $args = ['id' => $this->id, 'token' => $row->claim_token];
        $this->artisan('webhooks:recover', $args)->assertFailed();
        $admin = User::factory()->create(['role' => 'admin']);
        $args['--actor'] = $admin->id;
        $args['--sender-stopped'] = true;
        if ($sent) {
            $this->artisan('webhooks:recover', $args)->expectsQuestion('Kode autentikator admin', $this->otp($admin))->assertFailed();
            $args[$received ? '--received' : '--retry-unknown'] = true;
        }
        $this->artisan('webhooks:recover', [...$args, 'token' => 'stale'])->expectsQuestion('Kode autentikator admin', $this->otp($admin))->assertFailed();
        $this->artisan('webhooks:recover', $args)->expectsQuestion('Kode autentikator admin', $this->otp($admin))->assertSuccessful();
        $this->artisan('webhooks:recover', $args)->expectsQuestion('Kode autentikator admin', $this->otp($admin))->assertFailed();
        $audit = DB::table('audit_logs')->where('action', 'webhook.sender_recovered')->sole();
        $this->assertSame($this->id, $audit->subject_id);
        $metadata = json_decode($audit->after, true);
        $this->assertSame($sent ? ($received ? 'confirmed' : 'unknown') : 'unsent', $metadata['decision']);
        $this->assertSame('operator_attestation_only', $metadata['sender_state']);
        $this->assertSame('webhooks:recover', $metadata['command']);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertStringNotContainsString($row->claim_token, $audit->after);
        if ($received) {
            $this->assertDatabaseHas('webhook_deliveries', ['outcome' => 'confirmed', 'http_status' => null]);
            $confirmed = DB::table('webhook_deliveries')->sole();
            $this->assertNotNull($confirmed->delivered_at);
            $wib = Carbon::parse($confirmed->delivered_at)->timezone('Asia/Jakarta')->format('d M Y, H:i').' WIB';
            $this->actingAs(User::where('role', 'member')->sole())->get('/integrasi')->assertOk()
                ->assertSeeText('WEB-1')->assertSeeText('Penerimaan dikonfirmasi pada '.$wib)
                ->assertDontSeeText('Menunggu');
            $this->assertNull($this->race->popWebhook());

            return;
        }
        if ($sent) {
            $this->assertDatabaseHas('webhook_deliveries', ['outcome' => 'unknown', 'http_status' => null]);
            $this->assertNull($this->race->popWebhook());
            $this->travel(1)->minute();
        }
        Http::fake(fn () => Http::response('', 204));
        $this->race->popWebhook()->fire();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('X-SakuStok-Event-Id', $row->event_id));
        $this->assertDatabaseHas('webhook_deliveries', [
            'attempt' => $sent ? 2 : 1, 'event_id' => $row->event_id, 'http_status' => 204, 'outcome' => 'delivered',
        ]);
    }

    public function test_legacy_row_and_stale_retry_after_success(): void
    {
        // Baris lama dibuat sebelum event_id dan snapshot isi ada.
        DB::table('webhook_deliveries')->update(['event_id' => null, 'payload' => null]);
        Http::fake(fn () => Http::response('', 200));
        $this->race->popWebhook()->fire();
        $first = DB::table('webhook_deliveries')->sole();
        $this->assertNotNull($first->event_id);
        $stale = DB::table('webhook_deliveries')->insertGetId([
            'transaction_id' => $first->transaction_id, 'url' => $first->url, 'attempt' => 2, 'next_retry_at' => now(),
        ]);
        app(WebhookService::class)->deliver($stale);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $stale, 'outcome' => 'superseded', 'next_retry_at' => null]);
    }

    public function test_old_sender_cannot_persist_result_after_losing_ownership(): void
    {
        Http::fake(function () {
            DB::table('webhook_deliveries')->update(['claim_token' => 'replacement']);

            return Http::response('', 503);
        });
        $this->race->popWebhook()->fire();
        $this->assertDatabaseCount('webhook_deliveries', 1);
        $this->assertDatabaseHas('webhook_deliveries', ['claim_token' => 'replacement', 'http_status' => null]);
        $this->assertNull($this->race->popWebhook());
    }

    public function test_backoff_and_budget_apply_to_one_event(): void
    {
        Http::fake(fn () => Http::response('', 503));
        $event = DB::table('webhook_deliveries')->sole()->event_id;
        foreach ([1, 5, 15, 60, 360, 360, 360] as $i => $minutes) {
            $this->race->popWebhook()->fire();
            $next = DB::table('webhook_deliveries')->where('attempt', $i + 2)->sole();
            $this->assertSame($event, $next->event_id);
            $this->assertSame(now()->addMinutes($minutes)->toDateTimeString(), $next->next_retry_at);
            app(WebhookService::class)->deliver($next->id);
            Http::assertSentCount($i + 1);
            $this->travel($minutes)->minutes();
        }
        $this->race->popWebhook()->fire();
        Http::assertSentCount(8);
        $this->assertNull($this->race->popWebhook());
        $this->assertSame(8, DB::table('webhook_deliveries')->where('event_id', $event)
            ->where('outcome', 'failed')->where('http_status', 503)->whereNull('next_retry_at')->count());
    }

    public function test_timeout_and_changed_endpoint(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $this->race->popWebhook()->fire();
        $this->assertDatabaseHas('webhook_deliveries', ['attempt' => 1, 'outcome' => 'unknown', 'http_status' => null]);
        ApiCredential::query()->update(['webhook_url' => null]);
        $this->travel(1)->minute();
        $this->race->popWebhook()->fire();
        $this->assertDatabaseHas('webhook_deliveries', ['attempt' => 2, 'outcome' => 'cancelled', 'post_started_at' => null]);
        $this->assertDatabaseCount('webhook_deliveries', 2);
    }
}
