<?php

namespace Tests\Feature;

use App\Jobs\DispatchMemberWebhook;
use App\Jobs\ProcessTransaction;
use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Models\User;
use App\Services\AdminTransactionService;
use App\Services\ApprovalService;
use App\Services\CredentialService;
use App\Services\FraudMonitor;
use App\Services\H2hException;
use App\Services\IntegrityKey;
use App\Services\LedgerInspection;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\DigiflazzSendLock;
use App\Services\Suppliers\SupplierEvidence;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use App\Services\WebhookService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Regresi remediasi gabungan Codex + Gemini Neon (F-01 sampai F-11, Codex High 1-3, Medium).
 * Semua HTTP pemasok dipalsukan. Berjalan di SQLite dan MySQL 8.4 (suite MySQL memakai
 * koneksi yang sama). Skenario lintas proses OS ada di TransactionConcurrencyTest.
 */
class ConsolidatedRemediationTest extends TestCase
{
    use RefreshDatabase;

    private const PLN = 'Token: 1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh';

    private User $member;

    private Transaction $order;

    private TransactionProcessor $processor;

    private array $posts = [];

    private array $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->member = User::factory()->create();
        app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], 'https://1.1.1.1/receive');
        app(WalletService::class)->creditDeposit($this->member->id, 1, 20000);
        $this->order = app(TransactionService::class)->create($this->member, [
            'ref_id' => 'INV-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ]);
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'buyer-a',
            'h2h.key' => 'dummy-key', 'h2h.callback_secret' => 'test-only']);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        $this->order->update(['environment' => 'live']);
        $this->processor = app(TransactionProcessor::class);
        $this->travelTo($this->order->created_at);
        $this->ledger = app(LedgerInspection::class)->counts();
        // Mulai hitungan antrean dari nol (pembuatan pesanan sudah mengantre job awal).
        Queue::fake();
    }

    /**
     * Job transaksi dan webhook masuk antrean basis data nyata, yang menghormati afterCommit.
     * Dipakai untuk membuktikan job tidak terbit bila transaksi dibatalkan.
     */
    private function realQueue(): void
    {
        Queue::fake()->except([ProcessTransaction::class, DispatchMemberWebhook::class]);
        config(['queue.default' => 'database']);
    }

    /** @param callable(int, array): (array|string|null) $reply null berarti koneksi putus. */
    private function supplier(callable $reply, int $status = 200): void
    {
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function (Request $request, array $options) use ($reply, $status) {
            if (isset($options['progress'])) {
                $options['progress'](0, 0, 1, 1);
            }
            $this->posts[] = $request->data();
            $body = $reply(count($this->posts), $this->order->attempts()->latest('id')->firstOrFail()->request);
            if ($body === null) {
                return Http::failedConnection()($request);
            }

            return Http::response(is_array($body) ? ['data' => $body] : $body, $status);
        }]);
    }

    /**
     * Driver Digiflazz asli dengan kait yang berjalan sesudah kunci sesi diperoleh, tepat sebelum
     * pemeriksaan izin kirim. Dipakai untuk menggeser jam atau menggagalkan langkah sebelum I/O.
     */
    private function processorWith(Closure $afterLock): TransactionProcessor
    {
        $driver = new class($afterLock) extends DigiflazzDriver
        {
            public function __construct(private Closure $afterLock) {}

            public function sendGuarded(array $request, int $orderId, DigiflazzSendLock $lock, Closure $allowed): ?array
            {
                return parent::sendGuarded($request, $orderId, $lock, function () use ($allowed) {
                    ($this->afterLock)();

                    return $allowed();
                });
            }
        };

        return new TransactionProcessor(app(WalletService::class), $driver, app(WebhookService::class));
    }

    private function sendCallback(array $data): TestResponse
    {
        return $this->signedCallback(json_encode(['data' => $data]));
    }

    private function signedCallback(string $body, ?string $secret = 'test-only'): TestResponse
    {
        return $this->call('POST', '/api/callbacks/digiflazz', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $body, (string) $secret),
        ], $body);
    }

    private function success(array $request, array $extra = []): array
    {
        return [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN, 'price' => 18800, ...$extra];
    }

    private function state(): array
    {
        $attempt = $this->order->attempts()->latest('id')->first();
        $order = $this->order->refresh();

        return [
            'status' => $order->status, 'posts' => count($this->posts), 'token' => $order->send_token,
            'send_state' => $attempt?->send_state, 'result' => $attempt?->result,
            'purchases' => BalanceMutation::where('type', 'purchase')->count(),
            'refunds' => BalanceMutation::where('type', 'refund')->count(),
            'balance' => Balance::where('user_id', $this->member->id)->value('amount'),
            'webhooks' => DB::table('webhook_deliveries')->count(),
        ];
    }

    private function assertState(string $status, int $posts, ?string $sendState, ?string $result, int $refunds, int $webhooks): void
    {
        $this->assertSame([
            'status' => $status, 'posts' => $posts, 'token' => null, 'send_state' => $sendState, 'result' => $result,
            'purchases' => 1, 'refunds' => $refunds, 'balance' => $refunds ? 20000 : 500, 'webhooks' => $webhooks,
        ], $this->state());
    }

    private function audits(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    private function admin(array $attributes = []): User
    {
        return User::factory()->create(['role' => 'admin', ...$attributes]);
    }

    private function backupSeller(): void
    {
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->create(['buyer_sku_code' => 'BACKUP', 'priority' => 999, 'cost' => 18500]);
    }

    // ---------------------------------------------------------------- F-01: batas 15 menit

    public function test_window_closing_while_waiting_for_the_send_lock_refunds_once_without_io(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        // Pemilihan pada 14:59. Kunci sesi baru diperoleh pada 15:01 (antrean GET_LOCK atau CPU).
        $this->travelTo($this->order->created_at->copy()->addSeconds(899));
        $processor = $this->processorWith(fn () => $this->travelTo($this->order->created_at->copy()->addSeconds(901)));
        $processor->process($this->order->id);

        // Tidak ada byte HTTP. Klaim reserved -> unsent menang; dana kembali sekali.
        $this->assertState('failed', 0, 'unsent', 'unsent', 1, 1);
        $this->assertSame([1, 1], [$this->audits('transaction.unsent_recovered'), $this->audits('transaction.expired')]);
        $this->processor->poll();
        $this->processor->poll();
        $this->assertState('failed', 0, 'unsent', 'unsent', 1, 1);
        $this->assertSame($this->ledger, app(LedgerInspection::class)->counts());
        Queue::assertNotPushed(ProcessTransaction::class);
    }

    public function test_session_lock_failure_before_io_leaves_a_reserved_attempt_that_the_poller_recovers(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        $this->travelTo($this->order->created_at->copy()->addSeconds(600));
        $processor = $this->processorWith(fn () => throw new H2hException('99', 'Kunci pengiriman tidak tersedia.', 503));
        try {
            $processor->process($this->order->id);
            $this->fail('Kegagalan kunci harus diteruskan ke antrean.');
        } catch (H2hException $error) {
            $this->assertSame('99', $error->reason);
        }
        // Belum lewat 15 menit: izin dilepas, upaya tetap reserved (terbukti belum dikirim).
        $this->assertState('pending', 0, 'reserved', 'pending', 0, 0);
        // Melewati 15 menit tanpa retry: poller memenangkan reserved -> unsent. Tidak ada state yatim.
        $this->travelTo($this->order->created_at->copy()->addSeconds(901));
        $this->processor->poll();
        $this->assertState('failed', 0, 'unsent', 'unsent', 1, 1);
        $this->assertFalse($this->order->needs_review);
    }

    public function test_sender_that_already_claimed_is_never_refunded_at_the_boundary(): void
    {
        // Klaim reserved -> started menang pada 14:59, lalu respons hilang. Tidak ada refund otomatis.
        $this->supplier(fn () => null);
        $this->travelTo($this->order->created_at->copy()->addSeconds(899));
        $this->processor->process($this->order->id);
        $this->travelTo($this->order->created_at->copy()->addSeconds(901));
        $this->processor->poll();
        $this->assertState('pending', 1, 'started', 'pending', 0, 0);
        $this->assertTrue($this->order->needs_review);
    }

    // ---------------------------------------------------------------- F-05: penolakan awal

    public static function initialRejections(): iterable
    {
        foreach (['43', '62', '66', '68', '69'] as $rc) {
            yield 'rc '.$rc => [$rc];
        }
    }

    #[DataProvider('initialRejections')]
    public function test_retry_that_wins_the_first_send_claim_keeps_initial_rejection(string $rc): void
    {
        $this->backupSeller();
        $this->supplier(fn ($n, $request) => $n === 1
            ? [...$request, 'status' => 'Gagal', 'rc' => $rc]
            : $this->success($request));
        // Percobaan pertama gagal sebelum klaim (kunci sesi). Upaya dibuat tetapi tidak dikirim.
        $failing = $this->processorWith(fn () => throw new H2hException('99', 'Kunci pengiriman tidak tersedia.', 503));
        try {
            $failing->process($this->order->id);
        } catch (H2hException) {
        }
        $first = $this->order->attempts()->sole();
        $this->assertSame([0, 'reserved'], [count($this->posts), $first->send_state]);
        // Poller (proses lain) memakai ulang upaya itu: wasRecentlyCreated false, klaim pertama menang.
        $this->travel(61)->seconds();
        $this->processor->process($this->order->id);
        $first->refresh();
        $this->assertSame(['failed', true, 'started'], [$first->result, (bool) $first->initial_rejection, $first->send_state]);
        $this->assertSame($first->supplier_ref_id, $this->posts[0]['ref_id']);
        // Failover ke seller cadangan sesuai kebijakan, dari antrean.
        Queue::assertPushed(ProcessTransaction::class, 1);
        $this->processor->process($this->order->id);
        $this->assertSame(['success', 2], [$this->order->refresh()->status, count($this->posts)]);
        $this->assertSame('BACKUP', $this->posts[1]['buyer_sku_code']);
    }

    // ---------------------------------------------------------------- Codex High 2: hasil ambigu

    public static function ambiguous(): iterable
    {
        yield 'timeout jaringan sesudah klaim' => [fn () => null];
        yield 'respons rusak' => [fn () => '{"data": {"rc": "02"'];
        yield 'HTTP 200 tanpa identitas' => [fn () => ['rc' => '02']];
        yield 'Gagal rc 01 (timeout pemasok)' => [fn ($n, $r) => [...$r, 'status' => 'Gagal', 'rc' => '01']];
    }

    #[DataProvider('ambiguous')]
    public function test_started_request_with_ambiguous_result_is_never_posted_again(Closure $reply): void
    {
        $this->backupSeller();
        $this->supplier($reply);
        $this->processor->process($this->order->id);
        foreach ([61, 300, 840] as $second) {
            $this->travelTo($this->order->created_at->copy()->addSeconds($second));
            $this->processor->process($this->order->id);
            $this->processor->poll();
        }
        $this->travelTo($this->order->created_at->copy()->addMinutes(16));
        $this->processor->poll();
        // Satu POST saja, tanpa seller baru, tanpa refund. Tetap pending dan ditinjau.
        $this->assertState('pending', 1, 'started', 'pending', 0, 0);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(1, $this->order->attempts()->count());
    }

    public function test_acknowledged_reference_is_rechecked_with_the_same_reference_only(): void
    {
        $this->supplier(fn ($n, $request) => $n < 3 ? [...$request, 'status' => 'Pending', 'rc' => '03'] : $this->success($request));
        $this->processor->process($this->order->id);
        $this->travel(61)->seconds();
        $this->processor->process($this->order->id);
        $this->travel(61)->seconds();
        $this->processor->process($this->order->id);
        $this->assertSame('success', $this->order->refresh()->status);
        $this->assertCount(3, $this->posts);
        $this->assertCount(1, array_unique(array_column($this->posts, 'ref_id')));
        // Bukti pengakuan 03 pertama tetap tersimpan di riwayat append-only.
        $this->assertSame(['acknowledged', 'acknowledged', 'success'],
            DB::table('supplier_evidence')->orderBy('id')->pluck('classification')->all());
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
    }

    // ---------------------------------------------------------------- F-03: callback raw

    public function test_signed_callback_is_processed_from_the_exact_signed_bytes(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $request = $this->order->attempts()->sole()->request;
        $body = json_encode(['data' => [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => ' 12345 ', 'price' => ' 18800 ', 'message' => '']]);

        $this->signedCallback($body)->assertOk()->assertExactJson(['success' => true]);

        $attempt = $this->order->attempts()->sole();
        // Tanpa TrimStrings/ConvertEmptyStringsToNull: spasi tepi dan string kosong dipertahankan.
        $this->assertSame([' 12345 ', ' 18800 ', ''], [$attempt->raw_response['sn'], $attempt->raw_response['price'], $attempt->raw_response['message']]);
        $this->assertSame(' 12345 ', $this->order->refresh()->sn);
        // Harga berspasi bukan harga terverifikasi: pesanan sukses, ditinjau, modal tidak diubah.
        $this->assertSame([true, 19000], [$this->order->needs_review, $this->order->cost]);
        $issues = json_decode(DB::table('audit_logs')->where('action', 'transaction.success_review')->value('after'), true)['issues'];
        $this->assertSame(['price' => 'unverified'], $issues);
        // Bukti tersimpan byte demi byte sama dengan badan yang diautentikasi.
        $evidence = DB::table('supplier_evidence')->where('source', 'callback')->sole();
        $this->assertSame([$body, 'hmac-sha1:verified', 'verified_provider'], [Crypt::decryptString($evidence->payload), $evidence->signature, $evidence->trust]);
    }

    public function test_empty_signed_serial_is_kept_as_empty_string_not_null(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $request = $this->order->attempts()->sole()->request;
        $this->sendCallback($this->success($request, ['sn' => '']))->assertOk();
        $raw = $this->order->attempts()->sole()->raw_response;
        $this->assertArrayHasKey('sn', $raw);
        $this->assertSame('', $raw['sn']);
        $this->assertSame([null, true], [$this->order->refresh()->sn, $this->order->needs_review]);
    }

    public static function rejectedCallbacks(): iterable
    {
        yield 'signature salah' => ['{"data":{"ref_id":"X"}}', 'rahasia-lain', 403];
        yield 'JSON rusak bertanda tangan' => ['{"data":{"ref_id":', 'test-only', 422];
        yield 'data bukan objek' => ['{"data":"Sukses"}', 'test-only', 422];
        yield 'tanpa ref_id' => ['{"data":{"status":"Sukses"}}', 'test-only', 422];
    }

    #[DataProvider('rejectedCallbacks')]
    public function test_invalid_callback_never_changes_the_order(string $body, string $secret, int $status): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $before = [$this->order->refresh()->toArray(), $this->order->attempts()->sole()->toArray()];
        $this->signedCallback($body, $secret)->assertStatus($status);
        $this->assertSame($before, [$this->order->refresh()->toArray(), $this->order->attempts()->sole()->toArray()]);
        $this->assertSame(1, DB::table('supplier_evidence')->count());
    }

    // ---------------------------------------------------------------- F-06: callback hardening

    public function test_callback_in_a_different_trading_mode_is_not_acknowledged(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $request = $this->order->attempts()->sole()->request;
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'testing']);
        config(['h2h.testing' => true]);
        $this->sendCallback($this->success($request))->assertStatus(503)->assertJsonPath('success', false);
        $this->assertSame(['pending', 1], [$this->order->refresh()->status, DB::table('supplier_evidence')->count()]);
        // Pemasok mengirim ulang setelah mode kembali: diproses normal.
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        config(['h2h.testing' => false]);
        $this->sendCallback($this->success($request))->assertOk();
        $this->assertSame('success', $this->order->refresh()->status);
    }

    public function test_callback_from_another_supplier_account_is_held_for_review(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $request = $this->order->attempts()->sole()->request;
        config(['h2h.username' => 'buyer-b']);
        $this->sendCallback($this->success($request))->assertOk();
        $this->assertState('pending', 1, 'started', 'pending', 0, 0);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(1, $this->audits('transaction.callback_held'));
        $this->assertSame('buyer_mismatch', DB::table('supplier_evidence')->latest('id')->value('classification'));
    }

    public function test_conflicting_late_callback_is_stored_separately_without_moving_money(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $request = $this->order->attempts()->sole()->request;
        $this->sendCallback($this->success($request))->assertOk();
        $first = DB::table('supplier_evidence')->orderBy('id')->get();
        $this->sendCallback([...$request, 'status' => 'Gagal', 'rc' => '02'])->assertOk();

        $this->assertState('success', 1, 'started', 'success', 0, 1);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(1, $this->audits('transaction.conflict'));
        $rows = DB::table('supplier_evidence')->orderBy('id')->get();
        $this->assertSame(['acknowledged', 'success', 'conflict'], $rows->pluck('classification')->all());
        // Bukti sebelumnya tidak berubah; rantai hash utuh.
        $this->assertEquals($first->all(), $rows->take(2)->all());
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
    }

    // ---------------------------------------------------------------- F-10: stale sender

    public function test_stale_recheck_rejection_after_operator_settlement_is_not_a_conflict(): void
    {
        $admin = $this->admin();
        $this->supplier(function ($n, $request) use ($admin) {
            if ($n === 1) {
                return [...$request, 'status' => 'Pending', 'rc' => '03'];
            }
            // Selama cek ulang: callback 00 tiba, operator menyelesaikan pengirim yang dikira mati.
            $token = Transaction::findOrFail($this->order->id)->send_token;
            $this->sendCallback($this->success($request))->assertOk();
            $this->assertTrue($this->processor->settleStoppedSend($this->order->trx_id, $token, $admin->id, 'Worker cek ulang dianggap mati', $this->otp($admin)));

            return [...$request, 'status' => 'Gagal', 'rc' => '43'];
        });
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->travel(16)->minutes();
        $this->processor->process($this->order->id, $attempt->id);

        $this->assertState('success', 2, 'started', 'success', 0, 1);
        $this->assertSame(0, $this->audits('transaction.conflict'));
        $this->assertSame(1, DB::table('supplier_evidence')->where('source', 'stale_check')->count());
        $this->assertSame($admin->id, DB::table('audit_logs')->where('action', 'transaction.sender_recovered')->value('actor_id'));
    }

    // ---------------------------------------------------------------- F-08: job dan kunci cache

    public function test_check_job_that_cannot_get_the_order_lock_is_released_not_dropped(): void
    {
        $lock = Cache::lock(ProcessTransaction::lockKey($this->order->id), 90);
        $this->assertTrue($lock->get());
        $job = (new ProcessTransaction($this->order->id, 123))->withFakeQueueInteractions();
        $job->handle($this->processor);
        $job->assertReleased(ProcessTransaction::CHECK_RELEASE_SECONDS);
        Queue::assertNothingPushed();

        // Batas percobaan: gagal terlihat (failed_jobs), bukan dibuang diam-diam.
        $last = (new ProcessTransaction($this->order->id, 123))->withFakeQueueInteractions();
        $last->job->attempts = $last->tries;
        $last->handle($this->processor);
        $last->assertNotReleased();
        $last->assertFailed();
        $lock->release();
        $this->assertSame(0, count($this->posts));
    }

    public function test_losing_the_lock_in_a_later_round_does_not_dispatch_an_extra_job(): void
    {
        $this->backupSeller();
        $this->supplier(function ($n, $request) {
            if ($n === 1) {
                // Worker lain mengambil alih kunci pesanan sebelum putaran berikutnya.
                Cache::lock(ProcessTransaction::lockKey($this->order->id))->forceRelease();
                Cache::lock(ProcessTransaction::lockKey($this->order->id), 90)->get();

                return [...$request, 'status' => 'Gagal', 'rc' => '02'];
            }

            return $this->success($request);
        });
        (new ProcessTransaction($this->order->id))->handle($this->processor);
        // Hanya job failover dari jalur penyelesaian; tidak ada job lanjutan tambahan.
        Queue::assertPushed(ProcessTransaction::class, 1);
        $this->assertCount(1, $this->posts);
        Cache::lock(ProcessTransaction::lockKey($this->order->id))->forceRelease();
    }

    // ---------------------------------------------------------------- Codex High 1: refund manual

    private function legacyFailed(string $sendState, string $result): void
    {
        $seller = $this->order->product->sellers()->firstOrFail();
        $ref = 'S'.Str::ulid();
        $request = ['ref_id' => $ref, 'customer_no' => '00123451001', 'buyer_sku_code' => $seller->buyer_sku_code, 'max_price' => $seller->cost];
        $raw = $result === 'failed' ? [...$request, 'status' => 'Gagal', 'rc' => '02'] : null;
        $attempt = $this->order->attempts()->create([
            'supplier_product_id' => $seller->id, 'supplier_ref_id' => $ref, 'result' => $result, 'send_state' => $sendState,
            'request' => $request, 'raw_response' => $raw,
        ]);
        // Data lama: status gagal tanpa refund.
        $this->order->update(['supplier_product_id' => $seller->id, 'status' => 'failed', 'finalized_at' => now()]);
    }

    public static function unsafeLegacy(): iterable
    {
        yield 'upaya started tanpa hasil' => ['started', 'pending'];
        yield 'upaya data lama tanpa status' => ['', 'pending'];
        yield 'upaya reserved belum dipulihkan' => ['reserved', 'pending'];
        yield 'upaya sukses' => ['started', 'success'];
    }

    #[DataProvider('unsafeLegacy')]
    public function test_refund_is_refused_when_any_attempt_is_not_proven_terminal(string $sendState, string $result): void
    {
        $this->legacyFailed($sendState ?: 'started', $result);
        if ($sendState === '') {
            TransactionAttempt::query()->update(['send_state' => null]);
        }
        $this->travel(20)->minutes();
        $maker = $this->admin();
        try {
            $this->propose($maker, 'transaction.refund', $this->order->id, [], 'Refund data lama');
            $this->fail('Refund harus ditolak.');
        } catch (H2hException $error) {
            $this->assertSame('22', $error->reason);
        }
        $this->assertSame([0, 500, 0], [BalanceMutation::where('type', 'refund')->count(),
            Balance::where('user_id', $this->member->id)->value('amount'), DB::table('approval_requests')->count()]);
    }

    public function test_unsigned_legacy_failure_requires_reconciliation_even_with_a_signed_id_boundary(): void
    {
        $this->legacyFailed('started', 'failed');
        $id = (string) $this->order->attempts()->sole()->id;
        DB::table('settings')->updateOrInsert(['key' => 'evidence_baseline'],
            ['value' => $id.':'.IntegrityKey::mac('evidence.baseline', $id)]);
        $this->assertReason('22', fn () => $this->propose($this->admin(), 'transaction.refund', $this->order->id));
        $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());
    }

    public function test_refund_with_all_attempts_failed_needs_a_second_admin_and_runs_once(): void
    {
        $this->legacyFailed('started', 'failed');
        $attempt = $this->order->attempts()->sole();
        DB::transaction(function () use ($attempt) {
            $order = Transaction::lockForUpdate()->findOrFail($this->order->id);
            $attempt->update(['trust' => SupplierEvidence::VERIFIED]);
            SupplierEvidence::record($order, $attempt, 'callback', $attempt->raw_response, 'failed');
        });
        $maker = $this->admin();
        $checker = $this->admin();
        $approvals = app(ApprovalService::class);
        $requestId = (string) Str::uuid();
        $id = $this->propose($maker, 'transaction.refund', $this->order->id, [], 'Refund data lama', $requestId);
        // Kirim ulang pengajuan yang sama tidak membuat pengajuan kedua.
        $this->assertSame($id, $this->propose($maker, 'transaction.refund', $this->order->id, [], 'Refund data lama', $requestId));
        $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());
        // Pengaju tidak boleh menyetujui sendiri.
        $this->assertReason('13', fn () => $this->approve($maker, $id, 'Setuju sendiri'));
        $decision = (string) Str::uuid();
        $this->approve($checker, $id, 'Bukti gagal diperiksa', $decision);
        $this->approve($checker, $id, 'Bukti gagal diperiksa', $decision); // klik ganda: idempoten
        $this->assertReason('24', fn () => $this->approve($this->admin(), $id, 'Persetujuan ketiga'));
        $this->assertSame([1, 20000], [BalanceMutation::where('type', 'refund')->count(), Balance::where('user_id', $this->member->id)->value('amount')]);
        $row = DB::table('approval_requests')->find($id);
        $this->assertSame(['approved', $maker->id, $checker->id], [$row->status, (int) $row->maker_id, (int) $row->approver_id]);
        $audit = json_decode(DB::table('audit_logs')->where('action', 'approval.approved')->value('after'), true);
        $this->assertSame([$maker->id, $checker->id], [$audit['maker_id'], $audit['checker_id']]);
    }

    public function test_single_admin_cannot_refund_or_adjust_directly(): void
    {
        $this->legacyFailed('started', 'failed');
        $admin = $this->admin();
        $this->assertReason('22', fn () => app(AdminTransactionService::class)->handle($admin, $this->order, 'refund', 'Refund langsung', (string) Str::uuid()));
        $this->assertReason('13', fn () => app(WalletService::class)->adjust($admin, $this->member, 1000, 'Koreksi langsung', (string) Str::uuid()));
        $this->assertSame([0, 500], [BalanceMutation::where('type', 'refund')->count(), Balance::where('user_id', $this->member->id)->value('amount')]);
    }

    private function assertReason(string $reason, Closure $action): void
    {
        try {
            $action();
            $this->fail('Tindakan harus ditolak dengan kode '.$reason);
        } catch (H2hException $error) {
            $this->assertSame($reason, $error->reason, $error->getMessage());
        }
    }

    // ---------------------------------------------------------------- F-02: maker-checker

    public function test_balance_adjustment_changes_money_only_after_a_different_admin_approves(): void
    {
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $approvals = app(ApprovalService::class);
        $id = $this->propose($maker, 'balance.adjust', $this->member->id, ['amount' => 2500], 'Koreksi transfer');
        $this->assertSame(500, Balance::where('user_id', $this->member->id)->value('amount'));
        $this->approve($checker, $id, 'Bukti transfer cocok');
        $this->assertSame(3000, Balance::where('user_id', $this->member->id)->value('amount'));
        $after = json_decode(DB::table('audit_logs')->where('action', 'balance.adjusted')->value('after'), true);
        $this->assertSame([2500, $id, $maker->id], [$after['amount'], $after['approval_id'], $after['maker_id']]);
        $this->assertSame($checker->id, (int) DB::table('audit_logs')->where('action', 'balance.adjusted')->value('actor_id'));
        // Persetujuan yang sama tidak bisa dijalankan dua kali lewat adjust().
        $this->assertReason('24', fn () => app(WalletService::class)->adjust($checker, $this->member, 2500, 'Koreksi transfer',
            DB::table('approval_requests')->where('id', $id)->value('request_id'), $id));
        $this->assertSame(3000, Balance::where('user_id', $this->member->id)->value('amount'));
    }

    public function test_database_rejects_an_approver_equal_to_the_maker(): void
    {
        $admin = $this->admin();
        $id = $this->propose($admin, 'balance.adjust', $this->member->id, ['amount' => 100], 'Koreksi uji');
        $this->expectException(QueryException::class);
        DB::table('approval_requests')->where('id', $id)->update(['approver_id' => $admin->id]);
    }

    public static function staleCheckers(): iterable
    {
        yield 'pemeriksa dibekukan' => ['checker', ['status' => 'frozen']];
        yield 'pemeriksa diturunkan' => ['checker', ['role' => 'member']];
        yield 'pengaju dibekukan' => ['maker', ['status' => 'frozen']];
    }

    #[DataProvider('staleCheckers')]
    public function test_approval_rechecks_both_admins_inside_the_transaction(string $who, array $change): void
    {
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $id = $this->propose($maker, 'balance.adjust', $this->member->id, ['amount' => 100], 'Koreksi uji');
        // Objek sesi lama tetap admin; basis data sudah berubah.
        ($who === 'maker' ? $maker : $checker)->newQuery()->whereKey(($who === 'maker' ? $maker : $checker)->id)->update($change);
        $this->assertReason('13', fn () => $this->approve($checker, $id, 'Bukti diperiksa'));
        $this->assertSame(['pending', 500], [DB::table('approval_requests')->where('id', $id)->value('status'), Balance::where('user_id', $this->member->id)->value('amount')]);
    }

    public function test_expired_request_cannot_be_approved(): void
    {
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $id = $this->propose($maker, 'balance.adjust', $this->member->id, ['amount' => 100], 'Koreksi uji');
        $this->travel(ApprovalService::TTL_HOURS + 1)->hours();
        $this->assertReason('24', fn () => $this->approve($checker, $id, 'Terlambat diperiksa'));
        $this->assertSame(['expired', 500], [DB::table('approval_requests')->where('id', $id)->value('status'), Balance::where('user_id', $this->member->id)->value('amount')]);
    }

    public function test_phone_like_serial_is_hidden_until_two_admins_release_the_provider_value(): void
    {
        $phone = '081234567890';
        $this->supplier(fn ($n, $request) => $this->success($request, ['sn' => $phone]));
        $this->processor->process($this->order->id);
        $this->assertSame([null, true], [$this->order->refresh()->sn, $this->order->needs_review]);
        $this->assertNull($this->order->memberData()['sn']);
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $approvals = app(ApprovalService::class);
        $requestId = (string) Str::uuid();
        $id = $this->propose($maker, 'transaction.release_sn', $this->order->id, ['sn' => 'SN-KARANGAN'], 'SN asli dari pemasok', $requestId);
        $payload = json_decode(DB::table('approval_requests')->where('id', $id)->value('payload'), true);
        // Pengaju tidak bisa mengetik SN pengganti. Isi pengajuan hanya hash SN asli pemasok.
        $this->assertSame(['attempt_id', 'reason', 'sn_hash'], array_keys(Arr_sorted($payload)));
        $this->assertSame($this->order->serialMac($phone), $payload['sn_hash']);
        $this->assertNull($this->order->refresh()->sn);
        $this->approve($checker, $id, 'SN dicocokkan dengan pemasok');
        $this->assertSame([$phone, $phone], [$this->order->refresh()->sn, $this->order->memberData()['sn']]);
        // Webhook pembaruan memakai ID event dari pengajuan (idempoten).
        $this->assertSame(1, DB::table('webhook_deliveries')->where('event_id', $requestId)->count());
        $this->assertSame(2, DB::table('webhook_deliveries')->count());
    }

    public function test_resolve_without_complete_evidence_needs_two_admins(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request, ['sn' => '081234567890']));
        $this->processor->process($this->order->id);
        $admin = $this->admin();
        $this->assertReason('22', fn () => app(AdminTransactionService::class)->handle($admin, $this->order, 'resolve', 'Tutup tinjauan', (string) Str::uuid()));
        $this->assertTrue($this->order->refresh()->needs_review);
        $id = $this->propose($admin, 'transaction.resolve', $this->order->id, [], 'SN dikirim manual ke member');
        $this->approve($this->admin(), $id, 'Dikonfirmasi');
        $this->assertFalse($this->order->refresh()->needs_review);
    }

    public function test_admin_action_is_idempotent_by_request_id(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $this->travel(2)->minutes();
        $admin = $this->admin();
        $requestId = (string) Str::uuid();
        app(AdminTransactionService::class)->handle($admin, $this->order, 'check', 'Cek ulang', $requestId);
        $this->assertReason('24', fn () => app(AdminTransactionService::class)->handle($admin, $this->order, 'check', 'Cek ulang', $requestId));
        Queue::assertPushed(ProcessTransaction::class, 1);
        $this->assertSame(1, $this->audits('transaction.check'));
    }

    public function test_financial_alert_close_needs_two_admins_and_fraud_review_locks_the_actor(): void
    {
        $now = now();
        $alert = DB::table('fraud_alerts')->insertGetId([
            'fingerprint' => 'wallet:'.$this->member->id, 'rule' => 'wallet', 'level' => 'critical', 'subject_type' => 'user',
            'subject_id' => $this->member->id, 'user_id' => $this->member->id, 'summary' => 'Selisih saldo', 'evidence' => '{}',
            'state' => 'open', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $case = DB::table('fraud_alerts')->find($alert);
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $input = ['state' => 'resolved', 'note' => 'Selisih dijelaskan', 'version' => FraudMonitor::version($case)];
        $this->assertReason('22', fn () => app(FraudMonitor::class)->review($maker, $alert, $input));
        $frozen = $this->admin();
        $frozen->newQuery()->whereKey($frozen->id)->update(['status' => 'frozen']);
        $this->assertReason('13', fn () => app(FraudMonitor::class)->review($frozen, $alert, [...$input, 'state' => 'investigating']));

        $id = $this->propose($maker, 'fraud.close', $alert, $input, 'Selisih dijelaskan');
        $this->assertSame('open', DB::table('fraud_alerts')->where('id', $alert)->value('state'));
        $this->approve($checker, $id, 'Rekonsiliasi diperiksa');
        $this->assertSame(['resolved', $checker->id], [DB::table('fraud_alerts')->where('id', $alert)->value('state'),
            (int) DB::table('fraud_alerts')->where('id', $alert)->value('reviewer_id')]);
    }

    // ---------------------------------------------------------------- M4: SN historis

    public function test_historical_phone_like_serial_is_hidden_on_every_public_path(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        $this->processor->process($this->order->id);
        // SN lama tersimpan sebelum validator diperketat.
        $this->order->update(['sn' => 'WA 0812-3456-7890']);
        $this->assertNull($this->order->refresh()->memberData()['sn']);
        $this->actingAs($this->member)->get(route('orders.show', $this->order))->assertOk()->assertDontSee('0812-3456-7890');
        $this->actingAs($this->member)->get(route('orders.history'))->assertOk()->assertDontSee('0812-3456-7890');
        $this->actingAs($this->member)->getJson(route('orders.status', ['ids' => (string) $this->order->id]))->assertOk()
            ->assertDontSee('0812-3456-7890');
        $csv = $this->actingAs($this->member)->get(route('orders.export'))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('0812-3456-7890', $csv);
        // JSON API H2H memakai memberData().
        $this->assertNull($this->order->memberData()['sn']);
        // Webhook (baru, retry atau kirim ulang) membentuk badan dari memberData() saat dikirim.
        $this->assertStringNotContainsString('0812', json_encode(['data' => $this->order->memberData()]));
    }

    // ---------------------------------------------------------------- audit gagal: rollback atomik

    private ?string $failingAudit = null;

    private bool $auditHooked = false;

    /** Insert audit_logs dengan aksi ini gagal di tingkat koneksi, seperti galat basis data. */
    private function failAudit(string $action): void
    {
        $this->failingAudit = $action;
        if ($this->auditHooked) {
            return;
        }
        $this->auditHooked = true;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) {
            if ($this->failingAudit !== null && preg_match('/insert into [`"]?audit_logs[`"]?/i', $query)
                && in_array($this->failingAudit, $bindings, true)) {
                throw new RuntimeException('audit gagal: '.$this->failingAudit);
            }
        });
    }

    private function assertAuditFailure(string $action, Closure $run): void
    {
        $this->failAudit($action);
        try {
            $run();
            $this->fail('Kegagalan audit harus diteruskan.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('audit gagal: '.$action, $error->getMessage().' '.($error->getPrevious()?->getMessage() ?? ''));
        }
    }

    public function test_failed_success_review_audit_rolls_back_status_and_webhook(): void
    {
        $this->realQueue();
        $this->supplier(fn ($n, $request) => $this->success($request, ['price' => null]));
        $this->assertAuditFailure('transaction.success_review', fn () => $this->processor->process($this->order->id));
        $this->assertSame(['pending', null, 0, 0], [$this->order->refresh()->status, $this->order->sn,
            DB::table('webhook_deliveries')->count(), DB::table('jobs')->count()]);
        $this->assertSame('pending', $this->order->attempts()->sole()->result);
        $this->assertSame(0, DB::table('supplier_evidence')->count());
    }

    public function test_failed_unsent_recovery_audit_rolls_back_send_state_and_refund(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        $this->travelTo($this->order->created_at->copy()->addSeconds(600));
        try {
            $this->processorWith(fn () => throw new H2hException('99', 'kunci', 503))->process($this->order->id);
        } catch (H2hException) {
        }
        $this->travel(6)->minutes();
        $this->realQueue();
        $this->assertAuditFailure('transaction.unsent_recovered', fn () => $this->processor->poll());
        $this->assertSame(['pending', 'reserved', 'pending', 0, 500, 0], [$this->order->refresh()->status,
            $this->order->attempts()->sole()->send_state, $this->order->attempts()->sole()->result,
            BalanceMutation::where('type', 'refund')->count(), Balance::where('user_id', $this->member->id)->value('amount'),
            DB::table('webhook_deliveries')->count() + DB::table('jobs')->count()]);
    }

    public function test_failed_operator_audit_rolls_back_settlement(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        // Pengirim berhenti permanen sambil memegang izin; bukti gagal final tiba lewat callback.
        $this->order->update(['send_token' => $token = (string) Str::ulid()]);
        $this->sendCallback([...$this->order->attempts()->sole()->request, 'status' => 'Gagal', 'rc' => '02'])->assertOk();
        $this->assertSame(['pending', 'failed'], [$this->order->refresh()->status, $this->order->attempts()->sole()->result]);
        $this->realQueue();
        $this->travel(16)->minutes();
        $admin = $this->admin();
        $this->assertAuditFailure('transaction.sender_recovered', fn () => $this->processor->settleStoppedSend($this->order->trx_id, $token, $admin->id, 'Worker mati', $this->otp($admin)));
        $this->assertSame(['pending', $token, 0, 0, 0], [$this->order->refresh()->status, $this->order->send_token,
            BalanceMutation::where('type', 'refund')->count(), DB::table('webhook_deliveries')->count(), DB::table('jobs')->count()]);
    }

    public function test_failed_admin_action_audit_rolls_back_the_action(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $this->travel(2)->minutes();
        $this->realQueue();
        $this->assertAuditFailure('transaction.flag', fn () => app(AdminTransactionService::class)
            ->handle($this->admin(), $this->order, 'flag', 'Tandai uji', (string) Str::uuid()));
        $this->assertFalse($this->order->refresh()->needs_review);
        $this->assertAuditFailure('transaction.check', fn () => app(AdminTransactionService::class)
            ->handle($this->admin(), $this->order, 'check', 'Cek uji', (string) Str::uuid()));
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_failed_adjustment_or_approval_audit_rolls_back_money_and_approval(): void
    {
        [$maker, $checker] = [$this->admin(), $this->admin()];
        foreach (['balance.adjusted', 'approval.approved'] as $action) {
            $id = $this->propose($maker, 'balance.adjust', $this->member->id, ['amount' => 700], 'Koreksi uji '.$action);
            $this->assertAuditFailure($action, fn () => $this->approve($checker, $id, 'Diperiksa'));
            $this->assertSame(['pending', null, 500, 0], [DB::table('approval_requests')->where('id', $id)->value('status'),
                DB::table('approval_requests')->where('id', $id)->value('approver_id'),
                Balance::where('user_id', $this->member->id)->value('amount'), BalanceMutation::where('type', 'adjustment')->count()]);
            $this->failingAudit = null;
            $this->assertSame('rejected', $this->reject($checker, $id));
        }
    }

    // ---------------------------------------------------------------- Mutasi admin lain

    public function test_announcement_save_is_audited_and_rolled_back_with_its_audit(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/pengumuman', ['title' => 'Info', 'body' => 'Isi.', 'level' => 'info', 'is_published' => '1'])
            ->assertRedirect();
        $this->assertSame(1, $this->audits('announcement.saved'));

        $this->failAudit('announcement.saved');
        $this->actingAs($admin)->post('/admin/pengumuman', ['title' => 'Kedua', 'body' => 'Isi.', 'level' => 'info']);
        $this->assertSame(1, DB::table('announcements')->count());
    }

    public function test_demoted_admin_with_a_stale_session_cannot_scan(): void
    {
        $admin = $this->admin();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'member']);
        DB::table('security_events')->insert(array_fill(0, 6, ['event' => 'login.failed', 'ip' => '10.0.0.9', 'created_at' => now()]));
        try {
            app(FraudMonitor::class)->scan($admin);
            $this->fail('Admin yang sudah diturunkan masih bisa memindai.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(0, DB::table('fraud_alerts')->count());
        $this->assertSame(0, $this->audits('monitor.scan'));
    }
}

function Arr_sorted(array $value): array
{
    ksort($value);

    return $value;
}
