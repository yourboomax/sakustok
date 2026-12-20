<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ServiceReadiness;
use App\Services\TelegramAlerts;
use App\Services\TelegramTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramOpsTest extends TestCase
{
    use RefreshDatabase;

    private array $history = [];

    private MockHandler $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        $stack = HandlerStack::create($this->fake = new MockHandler);
        $stack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);
        $this->app->instance(Client::class, $client);
        $this->app->instance(TelegramTransport::class, new class($client) extends TelegramTransport
        {
            public function available(): bool
            {
                return true;
            }
        });
        config(['h2h.driver' => 'mock', 'telegram_ops' => [
            'enabled' => true, 'token' => '123:synthetic', 'chat' => '-991122',
            'minimum' => 500, 'fresh' => 10, 'order' => 5, 'deposit' => 7, 'cooldown' => 4,
        ]]);
    }

    private function success(): Response
    {
        return new Response(200, [], '{"ok":true,"result":{"message_id":1}}');
    }

    private function check(): string
    {
        return app(TelegramAlerts::class)->run();
    }

    private function snapshot(int $amount, int $age = 0, string $mode = 'mock'): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'supplier_balance'], ['value' => json_encode([
            'environment' => $mode, 'amount' => $amount, 'as_of' => now('Asia/Jakarta')->subMinutes($age)->format('d/m/Y H:i'),
        ])]);
    }

    private function message(int $index): string
    {
        $request = $this->history[$index]['request'];
        $this->assertSame('https://api.telegram.org/bot123:synthetic/sendMessage', (string) $request->getUri());
        $this->assertSame('POST', $request->getMethod());
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('-991122', $body['chat_id']);

        return $body['text'];
    }

    public function test_testing_without_explicit_fake_transport_never_attempts_delivery(): void
    {
        $this->app->forgetInstance(TelegramTransport::class);
        $this->fake->append($this->success());
        $this->assertSame('Simulasi tanpa pengiriman', $this->check());
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false]);
        $this->assertSame('Simulasi tanpa pengiriman', $this->check());
        $this->artisan('h2h:telegram --status')->expectsOutputToContain('Simulasi tanpa pengiriman')->assertSuccessful();
        $this->assertEmpty($this->history);
        $this->assertDatabaseMissing('telegram_ops', ['revision' => 1]);
    }

    public function test_operator_can_resume_exhausted_alert_after_fixing_delivery(): void
    {
        $this->fake->append(new Response(503), new Response(503), new Response(503), $this->success());
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('ditolak', $this->check());
            $this->travel(1)->minutes();
        }
        $this->assertSame('Tidak ada perubahan', $this->check());
        $this->travel(4)->minutes();
        $this->artisan('h2h:telegram --retry-failed')->assertSuccessful();
        $this->assertCount(3, $this->history);
        $this->assertSame('terkirim', $this->check());
        $this->assertSame('Tidak ada perubahan', $this->check());
    }

    public function test_disabled_incomplete_and_preview_do_not_send_or_change_state(): void
    {
        config(['telegram_ops.enabled' => false, 'telegram_ops.token' => null]);
        $this->artisan('h2h:telegram')->expectsOutput('Nonaktif')->assertSuccessful();
        $this->artisan('h2h:telegram --dry-run')->expectsOutputToContain('Data saldo')->assertSuccessful();
        config(['telegram_ops.enabled' => true]);
        $this->artisan('h2h:telegram')->assertFailed();
        config(['telegram_ops.token' => '123:synthetic', 'telegram_ops.minimum' => null]);
        $this->artisan('h2h:telegram')->assertFailed();
        $this->assertDatabaseMissing('telegram_ops', ['revision' => 1]);
        $this->assertEmpty($this->history);
        Http::assertNothingSent();
    }

    public function test_threshold_stale_data_deduplication_and_confirmed_recovery(): void
    {
        $this->fake->append($this->success(), $this->success(), $this->success(), $this->success());
        $this->snapshot(500);
        $this->assertSame('Tidak ada perubahan', $this->check());
        $this->snapshot(499);
        $this->assertSame('terkirim', $this->check());
        $this->assertSame("SakuStok [mock]\nPERINGATAN | Saldo pemasok rendah", $this->message(0));
        $this->travel(11)->minutes();
        $this->check();
        $this->assertSame("SakuStok [mock]\nPERINGATAN | Data saldo belum terverifikasi", $this->message(1));
        $this->snapshot(900, -3);
        $this->check();
        $this->snapshot(900, 0, 'live');
        $this->check();
        $this->snapshot(500);
        $this->check();
        $this->assertStringContainsString('PULIH | Saldo pemasok rendah', $this->message(2));
        $this->check();
        $this->snapshot(0);
        $this->check();
        $this->assertCount(3, $this->history);
        $this->travel(4)->minutes();
        $this->check();
        $this->assertCount(4, $this->history);
    }

    public function test_only_overdue_open_records_in_scope_trigger_aggregate_alerts(): void
    {
        $this->seed();
        $this->snapshot(500);
        $user = User::factory()->create();
        DB::table('transactions')->insert([
            'user_id' => $user->id, 'environment' => 'mock', 'product_id' => DB::table('products')->value('id'),
            'created_at' => now()->subMinutes(5), 'sku' => 'private', 'destination' => 'private',
            'trx_id' => 'private', 'ref_id' => 'private', 'cost' => 1, 'price' => 2, 'max_cost' => 1,
        ]);
        DB::table('deposits')->insert([
            'user_id' => $user->id, 'environment' => 'mock', 'merchant_ref' => 'private',
            'amount' => 100, 'method' => 'private', 'created_at' => now()->subDay(), 'expired_at' => now()->subMinutes(7),
        ]);
        $this->assertSame('Tidak ada perubahan', $this->check());
        $this->travel(1)->seconds();
        DB::table('transactions')->update(['mode' => 'sandbox']);
        DB::table('deposits')->update(['environment' => 'live']);
        $this->assertSame('Tidak ada perubahan', $this->check());
        DB::table('transactions')->update(['mode' => 'production']);
        DB::table('deposits')->update(['environment' => 'mock']);
        $this->fake->append($this->success(), $this->success());
        $this->check();
        $this->assertSame("SakuStok [mock]\nPERINGATAN | Pesanan tertahan\nPERINGATAN | Deposit tertahan", $this->message(0));
        DB::table('transactions')->update(['status' => 'success']);
        DB::table('deposits')->update(['status' => 'expired']);
        $this->check();
        $this->assertSame("SakuStok [mock]\nPULIH | Pesanan tertahan\nPULIH | Deposit tertahan", $this->message(1));
    }

    public function test_missing_scan_is_visible_even_with_an_existing_unknown_service(): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false]);
        $this->snapshot(500, 0, 'live');
        $this->fake->append($this->success(), $this->success(), $this->success());
        $scan = fn () => DB::table('settings')->updateOrInsert(['key' => 'monitor_last_scan'], ['value' => now()->toIso8601String()]);
        $scan();
        $this->check();
        $this->travel(11)->minutes();
        $this->snapshot(500, 0, 'live');
        $this->assertSame('terkirim', $this->check());
        $this->assertStringContainsString('PERINGATAN | Pemindaian operasional usang', $this->message(1));
        $scan();
        $this->check();
        $this->assertStringContainsString('PULIH | Pemindaian operasional usang', $this->message(2));
    }

    public function test_service_unknown_does_not_resolve_an_outage(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'monitor_last_scan'], ['value' => now()->toIso8601String()]);
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false]);
        $this->snapshot(500, 0, 'live');
        $report = fn ($state) => ['Pembelian' => ['state' => 'Siap'], 'Deposit' => ['state' => $state, 'reason' => 'private']];
        $this->mock(ServiceReadiness::class)->shouldReceive('report')->andReturn(
            $report('Terhambat'), $report('Belum terverifikasi'), $report('Siap')
        );
        $this->fake->append($this->success(), $this->success(), $this->success());
        $this->check();
        $this->check();
        $this->check();
        $this->check();
        $this->assertCount(3, $this->history);
        $this->assertSame("SakuStok [live]\nPERINGATAN | Layanan Deposit terhambat", $this->message(0));
        $this->assertStringNotContainsString('PULIH', $this->message(1));
        $this->assertStringContainsString('PULIH | Layanan Deposit terhambat', $this->message(2));
        Http::assertNothingSent();
    }

    public function test_backoff_retry_cap_and_redacted_failures(): void
    {
        $this->fake->append(new Response(429, [], '{"parameters":{"retry_after":120}}'),
            new \RuntimeException('123:synthetic -991122'), new Response(503));
        $this->assertSame('dibatasi', $this->check());
        $this->artisan('h2h:telegram --retry-failed')->expectsOutput('Menunggu')->assertSuccessful();
        $this->travel(119)->seconds();
        $this->assertSame('Menunggu', $this->check());
        $this->travel(1)->seconds();
        $this->assertSame('gagal jaringan', $this->check());
        $this->travel(1)->minutes();
        $this->assertSame('ditolak', $this->check());
        $this->travel(60)->minutes();
        $this->assertSame('Tidak ada perubahan', $this->check());
        $this->assertCount(3, $this->history);
        $this->assertDatabaseHas('telegram_ops', ['environment' => 'mock', 'sent_at' => null]);
        $status = app(TelegramAlerts::class)->run(status: true);
        foreach (['123:synthetic', '-991122'] as $secret) {
            $this->assertStringNotContainsString($secret, $status.json_encode(DB::table('telegram_ops')->get()));
        }
    }

    public function test_real_readiness_report_finds_missing_evidence_without_supplier_requests(): void
    {
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => null]);
        $this->fake->append($this->success());
        $this->assertSame('terkirim', $this->check());
        $message = $this->message(0);
        $this->assertStringContainsString('Data layanan Pembelian belum terverifikasi', $message);
        $this->assertStringContainsString('Layanan Deposit terhambat', $message);
        $this->assertStringNotContainsString('Saldo pemasok rendah', $message);
        Http::assertNothingSent();
    }

    public function test_redirect_is_never_followed_and_rejected_alert_cannot_recover(): void
    {
        $this->fake->append(new Response(302, ['Location' => 'https://invalid.example/']));
        $this->assertSame('ditolak', $this->check());
        $this->snapshot(500);
        $this->assertSame('Tidak ada perubahan', $this->check());
        $this->assertCount(1, $this->history);
    }

    public function test_simultaneous_runner_and_api_rejection(): void
    {
        $nested = null;
        $this->fake->append(function () use (&$nested) {
            $nested = $this->check();

            return new Response(200, [], '{"ok":false,"description":"private"}');
        });
        $this->assertSame('ditolak', $this->check());
        $this->assertSame('Menunggu', $nested);
        $this->assertSame('Tidak ada perubahan', $this->check());
        $this->assertCount(1, $this->history);
        $this->assertDatabaseHas('telegram_ops', ['environment' => 'mock', 'sent_at' => null]);
    }
}
