<?php

namespace Tests\Feature;

use App\Models\ApiCredential;
use App\Models\Transaction;
use App\Services\LogRetention;
use App\Services\WebhookService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\LiveOrderScenario;
use Tests\TestCase;

/** Gemini N-01 dan N-03: event webhook berdiri sendiri, dan pelepasan SN asli memicu event baru. */
class WebhookEventTest extends TestCase
{
    use LiveOrderScenario, RefreshDatabase;

    /** @var list<array{event: string, body: string, signature: string}> */
    private array $received = [];

    private int $endpoint = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootScenario();
        Http::fake(['https://1.1.1.1/receive' => function (Request $request) {
            $sequence = $request->header('X-SakuStok-Sequence')[0];
            $event = $request->header('X-SakuStok-Event-Id')[0];
            $this->assertSame('v2', $request->header('X-SakuStok-Version')[0]);
            $secret = ApiCredential::sole()->secret;
            $this->assertSame(hash_hmac('sha256', "v2.{$event}.transaction.updated.{$sequence}.".$request->body(), $secret),
                $request->header('X-SakuStok-Signature-V2')[0]);
            $this->received[] = ['sequence' => (int) $sequence] + ['event' => $request->header('X-SakuStok-Event-Id')[0], 'body' => $request->body(),
                'signature' => $request->header('X-SakuStok-Signature')[0]];

            return Http::response('', $this->endpoint);
        }]);
    }

    private function deliverDue(): void
    {
        foreach (DB::table('webhook_deliveries')->whereNotNull('next_retry_at')->where('next_retry_at', '<=', now())->orderBy('id')->pluck('id') as $id) {
            app(WebhookService::class)->deliver($id);
        }
    }

    private function sentCount(string $event): int
    {
        return count(array_filter($this->received, fn ($item) => $item['event'] === $event));
    }

    private function release(): string
    {
        $id = $this->propose($this->admin(), 'transaction.release_sn', $this->order->id);
        $this->approve($this->admin(), $id);

        return $this->approval($id)->request_id;
    }

    private function resend(string $event, ?string $requestId = null, array $change = []): TestResponse
    {
        return $this->actingAs($this->admin())->post(route('admin.transactions.webhook', $this->order), [
            'event_id' => $event, 'reason' => 'Endpoint reseller sudah diperbaiki', 'request_id' => $requestId ?? (string) Str::uuid(),
            'password' => 'password', ...$change]);
    }

    public function test_retention_removes_the_whole_expired_event_but_keeps_open_updates(): void
    {
        $this->succeedWith('081234567890');
        $this->endpoint = 503;
        $this->deliverDue();
        $this->travel(2)->minutes();
        $this->endpoint = 200;
        $this->deliverDue();
        $this->assertDatabaseCount('webhook_deliveries', 2);
        $this->travel(100)->days();
        $event = $this->release();
        app(LogRetention::class)->prune([], false);
        $this->assertSame($event, DB::table('webhook_deliveries')->sole()->event_id);
    }

    public function test_failed_second_event_is_resent_alone_after_the_reseller_fixes_the_endpoint(): void
    {
        // Event 1: sukses final, SN mirip nomor ponsel ditahan.
        $this->succeedWith('081234567890');
        $this->deliverDue();
        $first = $this->received[0]['event'];
        $this->assertNull(json_decode($this->received[0]['body'], true)['data']['sn']);

        // Dua admin melepas SN. Event 2 gagal HTTP 503.
        $second = $this->release();
        $this->assertNotSame($first, $second);
        $this->endpoint = 503;
        $this->deliverDue();
        $this->assertSame([1, 1], [$this->sentCount($first), $this->sentCount($second)]);
        $failed = DB::table('webhook_deliveries')->where('event_id', $second)->orderBy('attempt')->first();
        $this->assertSame(['failed', 503, null], [$failed->outcome, (int) $failed->http_status, $failed->delivered_at]);

        // Kegagalan Event 2 terlihat walau Event 1 sudah diterima.
        $page = $this->actingAs($this->admin())->get(route('admin.transactions.show', $this->order))->assertOk();
        $page->assertSee($first)->assertSee($second)->assertSee('503');

        // Reseller memperbaiki endpoint, admin menekan kirim ulang.
        $this->endpoint = 200;
        $this->resend($second)->assertSessionHasNoErrors()->assertSessionHas('notice');
        $this->deliverDue();
        $this->assertGreaterThan($this->received[0]['sequence'], $this->received[1]['sequence']);
        $this->assertSame($this->received[1]['sequence'], $this->received[2]['sequence']);
        $this->assertSame([1, 2], [$this->sentCount($first), $this->sentCount($second)], 'Event 1 tidak dikirim ulang');
        $rows = DB::table('webhook_deliveries')->orderBy('id')->get(['event_id', 'attempt', 'outcome']);
        $this->assertEquals([[$first, 1, 'delivered'], [$second, 1, 'failed'], [$second, 2, 'delivered']],
            $rows->map(fn ($row) => [$row->event_id, (int) $row->attempt, $row->outcome])->all());
        $this->assertSame(1, $this->audits('webhook.admin_resend'));

        // Isi Event 2 sama di kedua percobaan, memuat SN lewat memberSn(), dan bertanda tangan.
        $bodies = array_values(array_unique(array_column(array_filter($this->received, fn ($item) => $item['event'] === $second), 'body')));
        $this->assertCount(1, $bodies);
        $this->assertSame($this->order->refresh()->memberSn(), json_decode($bodies[0], true)['data']['sn']);
        $this->assertSame('081234567890', json_decode($bodies[0], true)['data']['sn']);
        // Event yang sudah diterima tidak dapat dikirim ulang.
        $this->resend($second)->assertSessionHasErrors();
        $this->resend($first)->assertSessionHasErrors();
        $this->assertSame(3, DB::table('webhook_deliveries')->count());
    }

    public function test_first_event_retried_after_release_still_carries_its_own_payload(): void
    {
        $this->endpoint = 503;
        $this->succeedWith('081234567890');
        $this->deliverDue();
        $first = $this->received[0]['event'];
        $second = $this->release();
        $this->endpoint = 200;
        $this->travel(1)->minutes();
        $this->deliverDue();
        $this->assertSame([2, 1], [$this->sentCount($first), $this->sentCount($second)]);
        $sn = [];
        foreach ($this->received as $item) {
            $sn[$item['event']][] = json_decode($item['body'], true)['data']['sn'];
        }
        $this->assertSame([[null, null], ['081234567890']], [$sn[$first], $sn[$second]]);
        // Snapshot terenkripsi: SN tidak terbaca dari basis data.
        $this->assertSame(0, DB::table('webhook_deliveries')->where('payload', 'like', '%081234567890%')->count());
    }

    public function test_exhausted_event_can_be_resent_once_per_request(): void
    {
        $this->endpoint = 503;
        $this->succeedWith(self::PLN);
        for ($i = 0; $i < 9; $i++) {
            $this->deliverDue();
            $this->travel(361)->minutes();
        }
        $event = $this->received[0]['event'];
        $this->assertSame([8, 0], [count($this->received), DB::table('webhook_deliveries')->whereNotNull('next_retry_at')->count()]);
        $this->endpoint = 200;
        $request = (string) Str::uuid();
        $this->resend($event, $request)->assertSessionHasNoErrors();
        $this->resend($event, $request)->assertSessionHasErrors();
        $this->deliverDue();
        $this->assertSame([9, 9], [count($this->received), DB::table('webhook_deliveries')->count()]);
    }

    public function test_resend_is_refused_for_unknown_events_wrong_passwords_and_failed_audits(): void
    {
        $this->endpoint = 503;
        $this->succeedWith(self::PLN);
        $this->deliverDue();
        $event = $this->received[0]['event'];
        $this->resend((string) Str::uuid())->assertSessionHasErrors();
        $this->resend($event, change: ['password' => 'salah'])->assertSessionHasErrors('password');
        $this->actingAs($this->member)->post(route('admin.transactions.webhook', $this->order))->assertForbidden();
        $before = DB::table('webhook_deliveries')->get();
        DB::connection()->beforeExecuting(function ($sql, $bindings) {
            if (str_contains($sql, 'audit_logs') && in_array('webhook.admin_resend', $bindings, true)) {
                throw new RuntimeException('Audit gagal');
            }
        });
        $this->resend($event)->assertStatus(500);
        $this->assertEquals($before, DB::table('webhook_deliveries')->get());
    }

    public static function foreignPayloads(): iterable
    {
        yield 'bukan ciphertext' => [fn () => '{"data":{"status":"failed"}}'];
        yield 'dipindah dari event lain' => [fn (Transaction $order) => Crypt::encryptString(json_encode([
            'transaction' => $order->id, 'event' => (string) Str::uuid(), 'body' => '{"data":{}}']))];
    }

    #[DataProvider('foreignPayloads')]
    public function test_tampered_or_moved_payload_is_never_sent(Closure $payload): void
    {
        $this->succeedWith(self::PLN);
        DB::table('webhook_deliveries')->update(['payload' => $payload($this->order)]);
        $this->deliverDue();
        $this->assertSame([], $this->received);
        $this->assertSame('snapshot_invalid', DB::table('webhook_deliveries')->sole()->outcome);
        $this->assertNull(DB::table('webhook_deliveries')->sole()->next_retry_at);
    }

    // ---------------------------------------------------------------- pelepasan SN dua admin

    public static function releasable(): iterable
    {
        yield 'mirip nomor ponsel' => ['081234567890', 'phone_like'];
        yield 'memuat tautan' => ['https://promo.example/klaim', 'contact'];
        yield 'memuat kontak' => ['Hubungi seller 12345', 'contact'];
        yield 'aksara lain' => ["\u{0410}BC-12345678", 'unicode'];
    }

    #[DataProvider('releasable')]
    public function test_provider_serial_is_released_unchanged_only_by_two_admins(string $sn, string $reason): void
    {
        $this->succeedWith($sn);
        $this->assertSame([null, null], [$this->order->sn, $this->order->memberSn()]);
        $this->assertSame($reason, $this->processor->heldSerial($this->order)['reason']);
        $maker = $this->admin();
        $id = $this->propose($maker, 'transaction.release_sn', $this->order->id, ['sn' => 'GANTI-SN'], 'Cocok dengan dashboard');
        // Payload memuat MAC SN, bukan SN atau ketikan admin.
        $this->assertStringNotContainsString('GANTI-SN', $this->approval($id)->payload);
        $this->assertStringNotContainsString($sn, $this->approval($id)->payload);
        $this->assertRefused('13', fn () => $this->approve($maker, $id));
        $this->assertNull($this->order->refresh()->memberSn());
        $this->approve($this->admin(), $id);
        $this->assertSame($sn, $this->order->refresh()->memberSn());
        $this->assertSame(1, DB::table('webhook_deliveries')->where('event_id', $this->approval($id)->request_id)->count());
        $this->assertSame([1, 1], [$this->audits('approval.proposed'), $this->audits('approval.approved')]);
        // SN yang diubah langsung di basis data tidak tampil sebagai SN yang dilepas.
        Transaction::whereKey($this->order->id)->update(['sn' => '089999999999']);
        $this->assertNull($this->order->refresh()->memberSn());
    }

    public static function neverReleasable(): iterable
    {
        yield 'kosong' => [fn () => ''];
        yield 'bukan teks' => [fn () => 12345];
        yield 'markup' => [fn () => '<script>alert(1)</script>'];
        yield 'baris baru' => [fn () => "123\nWA 081234567890"];
    }

    #[DataProvider('neverReleasable')]
    public function test_unverifiable_serial_stays_hidden_and_cannot_be_released(Closure $sn): void
    {
        $this->succeedWith($sn());
        $this->assertNull($this->order->memberSn());
        $this->assertTrue($this->order->needs_review);
        $this->assertRefused('22', fn () => $this->propose($this->admin(), 'transaction.release_sn', $this->order->id));
        $this->assertNull($this->order->refresh()->sn);
    }
}
