<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Models\User;
use App\Services\AdminTransactionService;
use App\Services\CredentialService;
use App\Services\H2hException;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use App\Services\WebhookService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\RaceTestCase;

/**
 * Regresi Tahap 2 dan remediasi Codex H1-H4, M1-M3, L1: respons HTTP non-2xx Digiflazz,
 * SN dan harga pemasok, pesanan tertunda lebih dari 15 menit dan keluaran ke member.
 * Semua HTTP dipalsukan; tidak ada permintaan ke Digiflazz.
 */
class TransactionHardeningTest extends RaceTestCase
{
    private const PLN = 'Token: 1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh';

    private User $member;

    private Transaction $order;

    private TransactionProcessor $processor;

    private array $posts = [];

    private array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->member = User::factory()->create();
        // Webhook memakai IP publik literal agar transport palsu dapat dipakai tanpa DNS.
        $this->keys = app(CredentialService::class)->issue($this->member, 'production', ['127.0.0.1'], 'https://1.1.1.1/receive');
        app(WalletService::class)->creditDeposit($this->member->id, 1, 20000);
        $this->order = app(TransactionService::class)->create($this->member, [
            'ref_id' => 'INV-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ]);
        // Identitas fiktif dan transport palsu. Tidak ada kredensial nyata.
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'buyer-a',
            'h2h.key' => 'dummy-key', 'h2h.callback_secret' => 'test-only']);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        $this->order->update(['environment' => 'live']);
        $this->processor = app(TransactionProcessor::class);
        $this->travelTo($this->order->created_at);
    }

    /** @param callable(int, array): (array|string|null) $reply null berarti koneksi putus. */
    private function supplier(callable $reply, int|callable $status = 200): void
    {
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function (Request $request, array $options) use ($reply, $status) {
            if (isset($options['progress'])) {
                $options['progress'](0, 0, 1, 1);
            }
            $this->posts[] = $request->data();
            $n = count($this->posts);
            $body = $reply($n, $this->order->attempts()->latest('id')->firstOrFail()->request);
            if ($body === null) {
                return Http::failedConnection()($request);
            }
            $code = is_callable($status) ? $status($n) : $status;

            return Http::response(is_array($body) ? ['data' => $body] : $body, $code);
        }]);
    }

    private function sendCallback(array $data): TestResponse
    {
        $body = json_encode(['data' => $data]);

        return $this->call('POST', '/api/callbacks/digiflazz', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $body, 'test-only'),
        ], $body);
    }

    private function money(): array
    {
        return [
            'status' => $this->order->refresh()->status,
            'refunds' => BalanceMutation::where('type', 'refund')->count(),
            'purchases' => BalanceMutation::where('type', 'purchase')->count(),
            'balance' => Balance::where('user_id', $this->member->id)->value('amount'),
        ];
    }

    private function assertMoney(string $status, int $refunds): void
    {
        $this->assertSame(
            ['status' => $status, 'refunds' => $refunds, 'purchases' => 1, 'balance' => $refunds ? 20000 : 500],
            $this->money(),
        );
    }

    // ---------------------------------------------------------------- HTTP non-2xx

    public static function responses(): iterable
    {
        $failed = fn ($request) => [...$request, 'status' => 'Gagal', 'rc' => '02', 'message' => 'Hubungi WA 081234567890', 'wa' => '081234567890', 'tele' => '@seller'];

        yield 'HTTP 200 sukses' => [200, fn ($r) => [...$r, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-1'], 'success', 0];
        yield 'HTTP 200 gagal rc 02' => [200, $failed, 'failed', 1];
        yield 'HTTP 400 gagal definitif rc 02' => [400, $failed, 'failed', 1];
        yield 'HTTP 400 penolakan awal rc 43' => [400, fn ($r) => [...$r, 'status' => 'Gagal', 'rc' => '43'], 'failed', 1];
        yield 'HTTP 400 identitas tidak lengkap' => [400, fn ($r) => [...$failed($r), 'customer_no' => null], 'pending', 0];
        yield 'HTTP 400 hanya rc' => [400, fn ($r) => ['rc' => '02'], 'pending', 0];
        yield 'HTTP 400 identitas tidak cocok' => [400, fn ($r) => [...$failed($r), 'buyer_sku_code' => 'LAIN'], 'pending', 0];
        yield 'HTTP 400 mengaku sukses' => [400, fn ($r) => [...$r, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'SN-1'], 'pending', 0];
        yield 'HTTP 400 mengaku tertunda' => [400, fn ($r) => [...$r, 'status' => 'Pending', 'rc' => '03'], 'pending', 0];
        yield 'HTTP 400 signature salah rc 41' => [400, fn ($r) => [...$r, 'status' => 'Gagal', 'rc' => '41'], 'pending', 0];
        yield 'HTTP 400 IP tidak dikenal rc 45' => [400, fn ($r) => [...$r, 'status' => 'Gagal', 'rc' => '45'], 'pending', 0];
        yield 'HTTP 401' => [401, $failed, 'pending', 0];
        yield 'HTTP 403' => [403, $failed, 'pending', 0];
        yield 'HTTP 429' => [429, $failed, 'pending', 0];
        yield 'HTTP 500' => [500, $failed, 'pending', 0];
        yield 'HTTP 200 identitas tidak cocok' => [200, fn ($r) => [...$failed($r), 'ref_id' => 'S-LAIN'], 'pending', 0];
        yield 'timeout' => [200, fn () => null, 'pending', 0];
        yield 'JSON rusak HTTP 200' => [200, fn () => '{"data": {"rc": "02"', 'pending', 0];
        yield 'JSON rusak HTTP 400' => [400, fn () => '{"data": {"rc": "02"', 'pending', 0];
        yield 'respons kosong HTTP 200' => [200, fn () => '', 'pending', 0];
        yield 'respons kosong HTTP 400' => [400, fn () => '', 'pending', 0];
        yield 'data bukan objek' => [400, fn () => ['data' => 'Gagal'], 'pending', 0];
    }

    #[DataProvider('responses')]
    public function test_supplier_response_is_final_only_with_verified_identity_and_code(int $status, \Closure $body, string $expected, int $refunds): void
    {
        $this->supplier(fn ($n, $request) => $body($request), $status);
        $this->processor->process($this->order->id);
        // Antrean dipalsukan. Jalankan job lanjutan seperti worker; tanpa seller cadangan pesanan gagal.
        $this->processor->process($this->order->id);
        $this->assertMoney($expected, $refunds);
        $this->assertCount(1, $this->posts);
        $raw = json_encode($this->order->attempts()->sole()->raw_response);
        foreach (['dummy-key', 'buyer-a', 'sign'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        if ($status !== 200) {
            // Pesan dan kontak seller dari respons non-2xx tidak disimpan.
            foreach (['081234567890', '@seller', 'Hubungi', 'message'] as $private) {
                $this->assertStringNotContainsString($private, $raw);
            }
        }
        if ($expected === 'pending') {
            // Respons ambigu tidak pernah memicu refund atau failover, juga setelah 15 menit.
            $this->travel(16)->minutes();
            $this->processor->poll();
            $this->assertMoney('pending', 0);
            $this->assertTrue($this->order->needs_review);
            $this->assertCount(1, $this->order->attempts()->get());
        }
    }

    public function test_http_400_definitive_rejection_fails_over_to_backup_seller(): void
    {
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->create([
            'buyer_sku_code' => 'BACKUP', 'priority' => 999, 'cost' => 18500,
        ]);
        $this->supplier(fn ($n, $request) => $n === 1
            ? [...$request, 'status' => 'Gagal', 'rc' => '02']
            : [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN], fn ($n) => $n === 1 ? 400 : 200);
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $this->assertMoney('success', 0);
        $this->assertSame('BACKUP', $this->posts[1]['buyer_sku_code']);
        $this->assertSame(self::PLN, $this->order->sn);
    }

    // ---------------------------------------------------------------- SN dan harga aktual (M2, M3)

    private function success(array $request, array $extra = []): array
    {
        return [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN, 'price' => 18800, ...$extra];
    }

    private function successReview(): ?array
    {
        $row = DB::table('audit_logs')->where('action', 'transaction.success_review')->where('subject_id', $this->order->id)->first();

        return $row ? json_decode($row->after, true) : null;
    }

    public function test_actual_provider_price_below_estimate_becomes_cost_without_review(): void
    {
        $this->assertSame(19000, $this->order->cost);
        $this->supplier(fn ($n, $request) => $this->success($request));
        $this->processor->process($this->order->id);
        $this->assertMoney('success', 0);
        $this->assertSame([18800, self::PLN, false], [$this->order->cost, $this->order->sn, $this->order->needs_review]);
        $this->assertNull($this->successReview());
    }

    public function test_actual_provider_price_as_digit_string_is_accepted(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request, ['price' => '18800']));
        $this->processor->process($this->order->id);
        $this->assertSame([18800, false], [$this->order->refresh()->cost, $this->order->needs_review]);
    }

    public function test_actual_provider_price_above_max_cost_is_kept_and_needs_review(): void
    {
        $above = $this->order->max_cost + 1;
        $this->supplier(fn ($n, $request) => $this->success($request, ['price' => $above]));
        $this->processor->process($this->order->id);
        $this->assertMoney('pending', 0);
        $this->assertTrue($this->order->needs_review);
        $this->assertNull($this->order->sn);
        $this->assertSame($above, $this->order->attempts()->sole()->raw_response['price']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.review_required']);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public static function unverifiablePrices(): iterable
    {
        yield 'tanpa harga' => [null];
        yield 'nol' => [0];
        yield 'negatif' => [-1];
        yield 'pecahan' => [18800.5];
        yield 'teks pecahan' => ['18800.00'];
        yield 'teks diawali nol' => ['018800'];
        yield 'teks dengan spasi' => [' 18800'];
        yield 'teks huruf' => ['Rp18800'];
        yield 'boolean' => [true];
        yield 'array' => [[18800]];
        yield 'teks negatif' => ['-18800'];
        yield 'teks kosong' => [''];
        yield 'integer 16 digit' => [1_000_000_000_000_000];
        yield 'teks 16 digit' => ['1000000000000000'];
        yield 'PHP_INT_MAX' => [PHP_INT_MAX];
        yield 'angka sangat besar' => [1.0E+23];
    }

    #[DataProvider('unverifiablePrices')]
    public function test_unverifiable_actual_price_keeps_estimate_and_needs_review(mixed $price): void
    {
        $this->supplier(function ($n, $request) use ($price) {
            $body = $this->success($request, ['price' => $price]);
            if ($price === null) {
                unset($body['price']);
            }

            return $body;
        });
        $this->processor->process($this->order->id);
        $this->assertMoney('success', 0);
        $this->assertSame([19000, self::PLN, true], [$this->order->cost, $this->order->sn, $this->order->needs_review]);
        $this->assertSame(['price' => 'unverified'], $this->successReview()['issues']);
    }

    public static function heldSerials(): iterable
    {
        yield 'kosong' => ['', 'missing'];
        yield 'tidak ada' => [null, 'missing'];
        yield 'angka' => [12345, 'missing'];
        yield 'baris baru' => ["123\nWA 081234567890", 'invalid'];
        yield 'markup' => ['<script>alert(1)</script>', 'invalid'];
        yield 'terlalu panjang' => [str_repeat('A', 256), 'invalid'];
        yield 'kontak seller' => ['Hubungi seller 12345', 'contact'];
        yield 'tautan promo' => ['https://promo.example/klaim', 'contact'];
        yield 'nomor +62' => ['SN 99 +62 812 3456 7890', 'contact'];
        yield 'mirip nomor ponsel' => ['081234567890', 'phone_like'];
    }

    #[DataProvider('heldSerials')]
    public function test_held_serial_keeps_success_hides_serial_audits_reason_and_preserves_evidence(mixed $sn, string $reason): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request, ['sn' => $sn]));
        $this->processor->process($this->order->id);
        $this->assertMoney('success', 0);
        $this->assertNull($this->order->sn);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(['sn' => $reason], $this->successReview()['issues']);
        // Bukti asli pemasok tetap tersimpan untuk tinjauan, tidak diperbaiki diam-diam.
        $this->assertSame($sn, $this->order->attempts()->sole()->raw_response['sn']);
        $this->actingAs($this->member)->get(route('orders.show', $this->order))->assertOk()
            ->assertDontSee('081234567890')->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('promo.example');
    }

    // ---------------------------------------------------------------- keluaran ke member (L1)

    public function test_api_json_returns_exact_public_fields_with_provider_serial(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        $this->processor->process($this->order->id);
        $time = (string) now()->timestamp;
        $response = $this->call('GET', '/api/v1/transactions/INV-1', [], [], [], [
            'HTTP_X_API_KEY' => $this->keys['key'], 'HTTP_X_TIMESTAMP' => $time,
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.', $this->keys['secret']), 'REMOTE_ADDR' => '127.0.0.1',
        ])->assertOk();
        $this->assertSame([
            'success' => true, 'code' => '00', 'data' => [
                'trx_id' => $this->order->trx_id, 'ref_id' => 'INV-1', 'sku' => 'ML86', 'destination' => '0012345',
                'zone' => '1001', 'price' => 19500, 'status' => 'success', 'sn' => self::PLN,
                'message' => 'Transaksi berhasil.', 'created_at' => $this->order->created_at->toIso8601String(),
            ],
        ], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_webhook_body_and_signature_contain_provider_serial_without_private_fields(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        Http::fake(['https://1.1.1.1/receive' => Http::response('', 204)]);
        $this->processor->process($this->order->id);
        $delivery = DB::table('webhook_deliveries')->where('transaction_id', $this->order->id)->sole();
        app(WebhookService::class)->deliver($delivery->id);
        $sent = collect(Http::recorded())->filter(fn ($pair) => $pair[0]->url() === 'https://1.1.1.1/receive');
        $this->assertCount(1, $sent);
        $request = $sent->first()[0];
        $this->assertTrue($request->hasHeader('X-SakuStok-Signature', hash_hmac('sha256', $request->body(), $this->keys['secret'])));
        $this->assertSame(['data' => [
            'trx_id' => $this->order->trx_id, 'ref_id' => 'INV-1', 'sku' => 'ML86', 'destination' => '0012345',
            'zone' => '1001', 'price' => 19500, 'status' => 'success', 'sn' => self::PLN,
            'message' => 'Transaksi berhasil.', 'created_at' => $this->order->created_at->toIso8601String(),
        ]], json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    private function csvRows(): array
    {
        $csv = $this->actingAs($this->member)->get(route('orders.export'))->assertOk()->streamedContent();
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    public function test_csv_parses_to_exact_row_with_provider_serial(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        $this->processor->process($this->order->id);
        $this->assertSame([
            ['tanggal', 'trx_id', 'ref_id', 'sku', 'produk', 'tujuan', 'zona', 'harga', 'status', 'sn'],
            [$this->order->created_at->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'), $this->order->trx_id, 'INV-1', 'ML86',
                '86 Diamonds', '0012345', '1001', '19500', 'Berhasil', self::PLN],
        ], $this->csvRows());
    }

    public static function formulaSerials(): iterable
    {
        yield 'sama dengan' => ['=HYPERLINK(1;2)'];
        yield 'plus' => ['+1234'];
        yield 'minus' => ['-1234'];
        yield 'spasi lalu sama dengan' => [' =1+1'];
    }

    #[DataProvider('formulaSerials')]
    public function test_csv_neutralizes_serial_that_starts_like_a_formula(string $sn): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request, ['sn' => $sn]));
        $this->processor->process($this->order->id);
        $this->assertSame($sn, $this->order->refresh()->sn);
        $this->assertSame("'".$sn, $this->csvRows()[1][9]);
        // API dan webhook tetap menerima SN asli tanpa awalan.
        $this->assertSame($sn, $this->order->memberData()['sn']);
    }

    public function test_member_page_shows_serial_and_hides_cost_and_seller(): void
    {
        $this->supplier(fn ($n, $request) => $this->success($request));
        $this->processor->process($this->order->id);
        $html = $this->actingAs($this->member)->get(route('orders.show', $this->order))->assertOk()
            ->assertDontSee('DEMO-ML86')->assertDontSee('18.800')->assertDontSee($this->order->attempts()->sole()->supplier_ref_id)
            ->getContent();
        // Baca elemen SN dari DOM, bukan pencarian substring.
        $dom = new \DOMDocument;
        $this->assertTrue(@$dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET));
        $nodes = (new \DOMXPath($dom))->query('//dd[@data-sn]');
        $this->assertSame(1, $nodes->length);
        $this->assertSame(self::PLN, $nodes->item(0)->textContent);
    }

    // ---------------------------------------------------------------- pesanan tertunda: hanya bukti pemasok (H1)

    private function stuck(string $kind = 'timeout'): TransactionAttempt
    {
        $this->supplier(fn ($n, $request) => $kind === 'ack' ? [...$request, 'status' => 'Pending', 'rc' => '03'] : null);
        $this->processor->process($this->order->id);
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertMoney('pending', 0);
        $this->assertTrue($this->order->needs_review);

        return $this->order->attempts()->sole();
    }

    /** Opsi wajib h2h:settle-stopped: admin aktif yang bertanggung jawab dan alasannya. */
    private function stoppedCommand(string $token)
    {
        return $this->artisan('h2h:settle-stopped', ['trx_id' => $this->order->trx_id, 'token' => $token,
            '--sender-stopped' => true, ...$this->operator()])->expectsQuestion('Kode autentikator admin', $this->otp($this->operator));
    }

    private function operator(): array
    {
        $this->operator ??= $this->admin();

        return ['--actor' => (string) $this->operator->id, '--reason' => 'Worker berhenti permanen'];
    }

    private ?User $operator = null;

    private function admin(array $attributes = []): User
    {
        return User::factory()->create(['role' => 'admin', ...$attributes]);
    }

    private function adminAction(User $admin, string $action): TestResponse
    {
        return $this->actingAs($admin)->from(route('admin.transactions.show', $this->order))
            ->post(route('admin.transactions.update', $this->order), [
                'action' => $action, 'reason' => 'Periksa bukti pemasok', 'password' => 'password', 'request_id' => (string) Str::uuid(),
            ]);
    }

    public function test_admin_has_no_endpoint_to_choose_an_outcome(): void
    {
        $this->assertFalse(Route::has('admin.transactions.settle'));
        $this->stuck('timeout');
        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/transaksi/'.$this->order->id.'/selesaikan', [
            'outcome' => 'failed', 'reason' => 'Coba paksa gagal', 'password' => 'password',
        ])->assertNotFound();
        $this->actingAs($admin)->get(route('admin.transactions.show', $this->order))->assertOk()
            ->assertDontSee('Selesaikan pesanan tertunda')->assertDontSee('name="outcome"', false)->assertDontSee('sender_stopped');
        $this->assertMoney('pending', 0);
    }

    public static function ambiguous(): iterable
    {
        yield 'timeout' => ['timeout'];
        yield 'rc 03 diakui tertunda' => ['ack'];
    }

    #[DataProvider('ambiguous')]
    public function test_ambiguous_result_past_15_minutes_stays_pending_through_admin_check_and_refund(string $kind): void
    {
        $this->stuck($kind);
        $admin = $this->admin();
        // Refund satu admin tidak ada lagi. Pengajuan refund dua admin pun ditolak untuk hasil ambigu.
        // Cek ulang tidak pernah mengubah ambigu menjadi final.
        $this->adminAction($admin, 'refund')->assertSessionHasErrors('action');
        $this->proposeTransactionAction($admin, $this->order->id, 'transaction.refund')->assertSessionHasErrors('h2h');
        $this->assertSame(0, DB::table('approval_requests')->count());
        $this->adminAction($admin, 'check')->assertSessionHasNoErrors();
        $this->processor->poll();
        $this->assertMoney('pending', 0);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame('pending', $this->order->attempts()->sole()->result);
        $this->assertSame(0, DB::table('webhook_deliveries')->count());
        // Cek ulang yang dicatat.
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.check')->where('actor_id', $admin->id)->count());
        if ($kind === 'ack') {
            // Hanya referensi yang diakui pemasok (rc 03) yang dicek ulang dengan referensi sama.
            Queue::assertPushed(ProcessTransaction::class, fn ($job) => $job->checkAttemptId === $this->order->attempts()->sole()->id);
        } else {
            Queue::assertNotPushed(ProcessTransaction::class, fn ($job) => $job->checkAttemptId !== null);
        }
    }

    public function test_rc_03_check_resends_the_same_reference_and_only_provider_success_finalizes(): void
    {
        $this->supplier(fn ($n, $request) => $n < 3 ? [...$request, 'status' => 'Pending', 'rc' => '03'] : $this->success($request));
        $this->processor->process($this->order->id);
        $this->travel(16)->minutes();
        $this->processor->poll();
        $attempt = $this->order->attempts()->sole();
        // Cek ulang kembali rc 03: tetap tertunda, bukan bukti final.
        $this->processor->process($this->order->id, $attempt->id);
        $this->assertMoney('pending', 0);
        $this->travel(2)->minutes();
        $this->processor->process($this->order->id, $attempt->id);
        $this->assertMoney('success', 0);
        $this->assertSame([self::PLN, 18800], [$this->order->sn, $this->order->cost]);
        $this->assertCount(3, $this->posts);
        $this->assertSame([$attempt->supplier_ref_id], array_values(array_unique(array_column($this->posts, 'ref_id'))));
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
    }

    public function test_late_failed_callback_after_15_minutes_refunds_once(): void
    {
        $attempt = $this->stuck('timeout');
        $failed = [...$attempt->request, 'status' => 'Gagal', 'rc' => '02'];
        $this->sendCallback($failed)->assertOk();
        $this->sendCallback($failed)->assertOk();
        $this->processor->poll();
        $this->assertMoney('failed', 1);
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
        $this->assertCount(1, $this->posts);
    }

    public function test_late_success_callback_after_15_minutes_records_provider_serial_and_price(): void
    {
        $attempt = $this->stuck('timeout');
        $this->sendCallback($this->success($attempt->request))->assertOk();
        $this->assertMoney('success', 0);
        $this->assertSame([self::PLN, 18800], [$this->order->sn, $this->order->cost]);
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
    }

    public function test_callback_with_wrong_identity_does_not_finalize(): void
    {
        $attempt = $this->stuck('timeout');
        foreach (['ref_id' => 'S-LAIN', 'customer_no' => '999', 'buyer_sku_code' => 'LAIN'] as $field => $value) {
            $this->sendCallback([...$this->success($attempt->request), $field => $value]);
            $this->sendCallback([...$attempt->request, 'status' => 'Gagal', 'rc' => '02', $field => $value]);
        }
        $this->processor->poll();
        $this->assertMoney('pending', 0);
    }

    public function test_late_success_after_refund_is_flagged_without_moving_money(): void
    {
        $attempt = $this->stuck('timeout');
        $this->sendCallback([...$attempt->request, 'status' => 'Gagal', 'rc' => '02'])->assertOk();
        $this->assertMoney('failed', 1);
        $this->sendCallback($this->success($attempt->request))->assertOk();
        $this->assertMoney('failed', 1);
        $this->assertNull($this->order->sn);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.conflict')->count());
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
    }

    // ---------------------------------------------------------------- izin kirim (H2)

    /** Keadaan sesudah pemilihan dikomit dan sebelum pengirim mencapai I/O, seperti worker yang mati. */
    private function reserved(?string $sendState = 'reserved'): array
    {
        $token = (string) Str::ulid();
        $seller = $this->order->product->sellers()->firstOrFail();
        $ref = 'S'.Str::ulid();
        $attempt = $this->order->attempts()->create([
            'supplier_product_id' => $seller->id, 'supplier_ref_id' => $ref, 'result' => 'pending', 'send_state' => $sendState,
            'request' => ['ref_id' => $ref, 'customer_no' => '00123451001', 'buyer_sku_code' => $seller->buyer_sku_code, 'max_price' => $seller->cost],
        ]);
        $this->order->update(['supplier_product_id' => $seller->id, 'send_token' => $token, 'buyer_hash' => hash('sha256', 'buyer-a')]);

        return [$attempt, $token];
    }

    public function test_sender_that_stopped_before_io_is_recovered_as_unsent_and_refunded_once(): void
    {
        [$attempt] = $this->reserved();
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->processor->poll();
        $this->assertMoney('failed', 1);
        $this->assertSame(['unsent', 'unsent'], [$attempt->refresh()->result, $attempt->send_state]);
        $this->assertNull($this->order->send_token);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.unsent_recovered')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.expired')->count());
        $this->assertCount(0, $this->posts);
    }

    public static function maybeSent(): iterable
    {
        yield 'pengirim sudah mulai I/O' => ['started'];
        yield 'data lama tanpa status kirim' => [null];
    }

    #[DataProvider('maybeSent')]
    public function test_sender_that_may_have_sent_keeps_the_token_and_stays_in_review(?string $state): void
    {
        [$attempt, $token] = $this->reserved($state);
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->adminAction($this->admin(), 'check')->assertSessionHasNoErrors();
        $this->assertMoney('pending', 0);
        $this->assertSame($token, $this->order->send_token);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame([$state, 'pending'], [$attempt->refresh()->send_state, $attempt->result]);
        // Tanpa bukti final, pemulihan pengirim berhenti juga menolak.
        $this->stoppedCommand($token)->assertFailed();
        $this->assertMoney('pending', 0);
    }

    public function test_early_recovery_denials_never_attribute_a_claimed_identity_or_expose_tokens(): void
    {
        [, $token] = $this->reserved('started');
        $args = ['trx_id' => $this->order->trx_id, 'token' => $token];
        $this->artisan('h2h:settle-stopped', $args)->assertFailed();
        $this->artisan('h2h:settle-stopped', $args + $this->operator())->assertFailed();
        $this->artisan('h2h:settle-stopped', $args + ['--reason' => 'x', '--sender-stopped' => true] + $this->operator())
            ->expectsQuestion('Kode autentikator admin', 'NOT_A_CODE')->assertFailed();
        $this->artisan('h2h:settle-stopped', $args + ['--sender-stopped' => true] + $this->operator())
            ->expectsQuestion('Kode autentikator admin', 'NOT_A_CODE')->assertFailed();
        $rows = DB::table('audit_logs')->where('action', 'transaction.recovery_denied')->orderBy('id')->get();
        $this->assertCount(4, $rows);
        $this->assertSame(['missing_actor', 'missing_attestation', 'invalid_reason', 'invalid_otp'],
            $rows->map(fn ($row) => json_decode($row->after, true)['reason'])->all());
        foreach ($rows as $row) {
            $this->assertNull($row->actor_id);
            $this->assertSame($this->order->id, $row->subject_id);
            $this->assertStringNotContainsString($token, $row->after);
            $this->assertStringNotContainsString('NOT_A_CODE', $row->after);
            $meta = json_decode($row->after, true);
            $this->assertSame('denied', $meta['outcome']);
            $this->assertTrue(Str::isUuid($meta['correlation_id']));
            $this->assertSame(function_exists('posix_geteuid') ? posix_geteuid() : null, $meta['process']['effective_uid']);
        }
    }

    public function test_cli_lease_release_keeps_started_and_cannot_trigger_another_send(): void
    {
        [$attempt, $token] = $this->reserved('started');
        $args = ['trx_id' => $this->order->trx_id, 'token' => $token, '--sender-stopped' => true,
            '--release-lease' => true, ...$this->operator()];
        $release = fn () => $this->artisan('h2h:settle-stopped', $args)
            ->expectsQuestion('Kode autentikator admin', $this->otp($this->operator));
        $release()->assertFailed();
        $this->assertSame($token, $this->order->refresh()->send_token);
        $this->travel(16)->minutes();
        $release()->assertSuccessful();
        $this->processor->poll();
        $this->processor->process($this->order->id);
        $this->assertMoney('pending', 0);
        $this->assertNull($this->order->send_token);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame('started', $attempt->refresh()->send_state);
        $this->assertDatabaseCount('transaction_attempts', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.lease_released', 'actor_id' => $this->operator->id]);
    }

    public function test_stopped_sender_with_late_success_evidence_settles_with_provider_serial_and_price(): void
    {
        [$attempt, $token] = $this->reserved('started');
        $this->travel(16)->minutes();
        // Bukti datang lewat callback selama token masih dipegang: disimpan, belum difinalkan.
        $this->sendCallback($this->success($attempt->request))->assertOk();
        $this->assertMoney('pending', 0);
        $this->assertSame('success', $attempt->refresh()->result);
        // Token salah atau tanpa konfirmasi operator ditolak.
        $this->assertSame(1, Artisan::call('h2h:settle-stopped', ['trx_id' => $this->order->trx_id, 'token' => $token]));
        $this->stoppedCommand('salah')->assertFailed();
        $this->assertMoney('pending', 0);
        $this->stoppedCommand($token)->assertSuccessful();
        $this->assertMoney('success', 0);
        $this->assertSame([self::PLN, 18800, null], [$this->order->sn, $this->order->cost, $this->order->send_token]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.sender_recovered')->count());
        $this->stoppedCommand($token)->assertFailed();
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
    }

    public function test_sender_response_after_its_token_was_revoked_is_kept_as_evidence(): void
    {
        $token = null;
        $this->supplier(function ($n, $request) use (&$token) {
            // Selama HTTP: bukti gagal tiba lewat callback, operator memulihkan pengirim yang dikira mati.
            $token = Transaction::findOrFail($this->order->id)->send_token;
            $this->sendCallback([...$request, 'status' => 'Gagal', 'rc' => '02'])->assertOk();
            $this->travel(16)->minutes();
            $this->assertTrue($this->processor->settleStoppedSend($this->order->trx_id, $token, ($admin = $this->admin())->id, 'Worker berhenti permanen', $this->otp($admin)));

            return $this->success($request);
        });
        $this->processor->process($this->order->id);
        $this->assertNotNull($token);
        // Respons sukses pengirim tidak dibuang dan tidak memindahkan uang: konflik untuk tinjauan.
        $this->assertMoney('failed', 1);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.conflict')->count());
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
    }

    // ---------------------------------------------------------------- admin lama (H4)

    public static function staleAdmins(): iterable
    {
        yield 'dibekukan' => [['status' => 'frozen']];
        yield 'diturunkan menjadi member' => [['role' => 'member']];
        yield 'email belum terverifikasi' => [['email_verified_at' => null]];
    }

    #[DataProvider('staleAdmins')]
    public function test_admin_changed_after_session_loaded_cannot_refund_check_or_review(array $change): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Gagal', 'rc' => '02']);
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $this->assertMoney('failed', 1);
        // Anomali ledger lama: refund hilang. Hanya admin aktif yang boleh memperbaikinya.
        $this->journalFixture('delete', fn () => BalanceMutation::where('type', 'refund')->delete());
        Balance::where('user_id', $this->member->id)->update(['amount' => 500]);
        $admin = $this->admin();
        User::whereKey($admin->id)->update($change);
        $service = app(AdminTransactionService::class);
        foreach (['check', 'flag', 'resolve'] as $action) {
            try {
                $service->handle($admin, $this->order, $action, 'Sesi lama', (string) Str::uuid());
                $this->fail("Admin tidak aktif tidak boleh $action.");
            } catch (H2hException $error) {
                $this->assertSame('13', $error->reason);
            }
        }
        // Refund hanya lewat pengajuan dua admin; admin lama juga tidak boleh mengajukan.
        try {
            $this->propose($admin, 'transaction.refund', $this->order->id, [], 'Sesi lama');
            $this->fail('Admin tidak aktif tidak boleh mengajukan refund.');
        } catch (H2hException $error) {
            $this->assertSame('13', $error->reason);
        }
        $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('actor_id', $admin->id)->count());
        // Dua admin aktif memperbaiki sekali, dengan audit.
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $id = $this->propose($maker, 'transaction.refund', $this->order->id, [], 'Perbaikan ledger');
        $this->approve($checker, $id, 'Ledger diperiksa');
        $this->assertMoney('failed', 1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'approval.approved')->where('actor_id', $checker->id)->count());
    }

    // ---------------------------------------------------------------- lanjutan failover (M1)

    private function sellers(int $count): void
    {
        $product = Product::where('sku', 'ML86')->firstOrFail();
        for ($i = 1; $i <= $count; $i++) {
            $product->sellers()->create(['buyer_sku_code' => 'BACKUP-'.$i, 'priority' => 100 + $i, 'cost' => 18500]);
        }
    }

    private function job(): ProcessTransaction
    {
        return new ProcessTransaction($this->order->id);
    }

    public function test_failover_past_the_round_limit_continues_in_a_new_job_until_every_seller_is_tried(): void
    {
        $this->sellers(11);
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Gagal', 'rc' => '02']);
        $this->job()->handle($this->processor);
        $this->assertCount(ProcessTransaction::MAX_ROUNDS, $this->posts);
        $this->assertMoney('pending', 0);
        // Batas putaran tidak membuat pesanan menggantung: job lanjutan dijadwalkan.
        $continuations = Queue::pushed(ProcessTransaction::class, fn ($job) => $job->queue === 'transactions');
        $this->assertNotEmpty($continuations);
        $continuations->last()->handle($this->processor);
        $this->assertMoney('failed', 1);
        $this->assertCount(12, $this->posts);
        $this->assertCount(12, array_unique(array_column($this->posts, 'ref_id')));
        $this->assertCount(12, array_unique(array_column($this->posts, 'buyer_sku_code')));
        $this->assertSame(12, $this->order->attempts()->count());
        $this->assertSame(1, DB::table('webhook_deliveries')->count());
    }

    public function test_lost_failover_dispatch_is_rediscovered_by_the_poller_from_stored_state(): void
    {
        $this->sellers(1);
        $this->supplier(fn ($n, $request) => $n === 1 ? [...$request, 'status' => 'Gagal', 'rc' => '02'] : $this->success($request));
        // Worker mati atau dispatch hilang sesudah komit: job failover tidak pernah berjalan.
        $this->processor->process($this->order->id);
        $this->assertSame([$this->order->attempts()->sole()->id, null], [$this->processor->failoverReady($this->order->id), $this->order->refresh()->send_token]);
        $this->travel(2)->minutes();
        $this->processor->poll();
        $polled = Queue::pushed(ProcessTransaction::class, fn ($job) => $job->queue === 'poller');
        $this->assertCount(1, $polled);
        $polled->sole()->handle($this->processor);
        $this->assertMoney('success', 0);
        $this->assertSame('BACKUP-1', $this->posts[1]['buyer_sku_code']);
        // Job failover asli yang terlambat tidak mengirim ulang.
        Queue::pushed(ProcessTransaction::class, fn ($job) => $job->queue === 'transactions')->each->handle($this->processor);
        $this->assertCount(2, $this->posts);
    }

    public function test_poller_after_the_15_minute_send_window_refunds_without_trying_remaining_sellers(): void
    {
        // Kebijakan saat ini: tidak ada pengiriman baru sesudah 15 menit. Keputusan bisnis tercatat di laporan.
        $this->sellers(1);
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Gagal', 'rc' => '02']);
        $this->processor->process($this->order->id);
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertMoney('failed', 1);
        $this->assertCount(1, $this->posts);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.expired')->count());
        Queue::pushed(ProcessTransaction::class)->each->handle($this->processor);
        $this->assertCount(1, $this->posts);
        $this->assertMoney('failed', 1);
    }
}
