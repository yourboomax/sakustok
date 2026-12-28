<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Models\ApiCredential;
use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\CatalogSyncService;
use App\Services\CredentialService;
use App\Services\EvidenceArtifact;
use App\Services\H2hException;
use App\Services\LedgerInspection;
use App\Services\Suppliers\DigiflazzSendLock;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\TwoFactorService;
use App\Services\WalletService;
use Database\Factories\UserFactory;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\FakesOmnisaku;
use Tests\RaceTestCase;

/**
 * Remediasi Codex H1-H4: konkurensi nyata di MySQL InnoDB dengan proses OS terpisah.
 *
 * Penghalang memakai kunci yang benar-benar dipegang (baris InnoDB atau GET_LOCK) dan
 * pengamatan information_schema bahwa proses lain sedang menunggu kunci itu, bukan sleep.
 * Setiap tes menghitung terpisah: POST pemasok, upaya, debit, refund, kredit, finalisasi,
 * webhook dan konsistensi ledger.
 */
class TransactionConcurrencyTest extends RaceTestCase
{
    use FakesOmnisaku;

    private const PLN = 'Token: 1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh';

    private User $member;

    private Transaction $order;

    private TransactionProcessor $processor;

    private string $postsFile;

    private int $localPosts = 0;

    private array $ledger;

    /** Transaksi terluar yang dibatalkan proses anak terakhir. */
    private int $rollbacks = 0;

    /** @var list<Process> */
    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB dan proses OS terpisah.');
        }
        $this->assertSame('InnoDB', DB::selectOne("select engine as engine from information_schema.tables where table_schema = database() and table_name = 'transactions'")->engine);
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $this->member = User::factory()->create();
        app(CredentialService::class)->issue($this->member, 'production', [], 'https://example.org/hook');
        app(WalletService::class)->creditDeposit($this->member->id, 1, 20000);
        $this->order = app(TransactionService::class)->create($this->member, [
            'ref_id' => 'INV-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ]);
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'buyer-a',
            'h2h.key' => 'dummy', 'h2h.callback_secret' => 'test-only']);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        $this->order->update(['environment' => 'live']);
        $this->processor = app(TransactionProcessor::class);
        $this->travelTo($this->order->created_at);
        $this->postsFile = tempnam(sys_get_temp_dir(), 'posts');
        $this->ledger = app(LedgerInspection::class)->counts();
    }

    protected function tearDown(): void
    {
        // Tes yang gagal di tengah penghalang tidak boleh meninggalkan kunci atau proses anak.
        foreach ($this->children as $child) {
            $child->stop(0);
        }
        if (config('database.connections.holder')) {
            $holder = DB::connection('holder');
            while ($holder->transactionLevel() > 0) {
                $holder->rollBack();
            }
            DB::purge('holder');
        }
        if (isset($this->postsFile) && is_file($this->postsFile)) {
            unlink($this->postsFile);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- alat bantu

    private function actor(array $op): Process
    {
        $child = new Process([PHP_BINARY, base_path('tests/transaction-actor.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);
        $child->setInput(json_encode([$this->race->target(), now()->toDateTimeString(), $op])."\n");
        $child->setTimeout(60);
        $child->start();
        $this->children[] = $child;
        $this->assertTrue($child->waitUntil(fn ($type, $data) => $type === Process::OUT && str_contains($data, "\n")), $child->getErrorOutput());
        $this->assertNotSame((int) DB::selectOne('select connection_id() as id')->id, $this->connectionOf($child));

        return $child;
    }

    private function connectionOf(Process $child): int
    {
        return (int) strtok($child->getOutput(), "\n");
    }

    /** @return array{0: string, 1: int} hasil aksi dan jumlah job ProcessTransaction yang didorong anak. */
    private function finish(Process $child, int $exit = 0): array
    {
        $this->assertSame($exit, $child->wait(), $child->getErrorOutput());
        if ($exit !== 0) {
            return ['', 0];
        }
        $this->assertSame(1, preg_match('/^RESULT (.+)$/m', $child->getOutput(), $match), $child->getOutput());

        $result = json_decode(trim($match[1]), true, flags: JSON_THROW_ON_ERROR);
        $this->rollbacks = array_pop($result);

        return $result;
    }

    /**
     * Amati proses anak benar-benar menunggu kunci yang dipegang induk: pernyataan penguncian
     * baris (FOR UPDATE atau LOCK IN SHARE MODE) atau GET_LOCK yang sedang berjalan di sesinya.
     * Akun uji tidak punya hak PROCESS, jadi innodb_trx tidak dapat dibaca. Processlist akun
     * sendiri cukup: pernyataan penguncian satu baris yang tetap berjalan selama induk memegang
     * kuncinya berarti anak sedang antre pada kunci tersebut.
     */
    private function assertWaiting(Process $child, string $on, ?Connection $observer = null): void
    {
        $observer ??= DB::connection();
        $id = $this->connectionOf($child);
        $deadline = microtime(true) + 15;
        do {
            $query = $observer->table('information_schema.processlist')->where('id', $id)->where('command', '!=', 'Sleep');
            $waiting = $on === 'row'
                ? $query->where(fn ($q) => $q->where('info', 'like', '%for update%')->orWhere('info', 'like', '%lock in share mode%'))->exists()
                : $query->where('info', 'like', '%get_lock(%')->exists();
            if (! $waiting) {
                usleep(10000);
            }
        } while (! $waiting && $child->isRunning() && microtime(true) < $deadline);
        $this->assertTrue($waiting, "Proses anak tidak menunggu kunci $on. ".$child->getOutput().$child->getErrorOutput());
    }

    private function holder(): Connection
    {
        config(['database.connections.holder' => config('database.connections.'.DB::getDefaultConnection())]);
        $holder = DB::connection('holder');
        $this->assertNotSame(DB::getPdo(), $holder->getPdo());

        return $holder;
    }

    public function test_two_late_partial_confirmations_credit_the_member_once(): void
    {
        config(['h2h.driver' => 'omnisaku', 'h2h.shared_account' => false]);
        $this->prepareKeys(['orders' => true]);
        $service = ['type' => 'sosmed', 'origin' => 'omnisaku', 'category' => 'instagram', 'product' => 'Instagram', 'region' => null,
            'variant_id' => 7, 'sku' => 'SOC-7', 'name' => 'Instagram Views', 'available' => true, 'stock' => null,
            'price_unit' => 'per_1000', 'unit_cost_idr' => 5001, 'min_qty' => 100, 'max_qty' => 10000, 'nickname_check' => false,
            'fields' => [$this->field('target', 'Tujuan', null), $this->field('quantity', 'Jumlah', '^[0-9]+$')],
            'input_kind' => 'text', 'input_version' => hash('sha256', 'input')];
        $response = ['ref_id' => 'P-1', 'variant_id' => 7, 'type' => 'sosmed', 'sku' => 'SOC-7', 'target' => 'contoh_akun',
            'region' => null, 'target_zone' => null, 'quantity' => 333, 'total_cost_idr' => 1666, 'refunded' => false];
        $this->partner(function ($endpoint, $body) use ($service, $response) {
            if ($endpoint === 'catalog') {
                return $this->catalog($body['type'] === 'sosmed' ? [$service] : []);
            }
            $this->assertSame('orders', $endpoint);

            return [201, ['data' => $response + ['reference' => $body['reference'], 'status' => 'success', 'delivered_quantity' => 333, 'refunded_amount_idr' => 0]]];
        });
        app(CatalogSyncService::class)->run();
        $user = User::factory()->create();
        app(WalletService::class)->creditDeposit($user->id, 2, 100000);
        $order = app(TransactionService::class)->create($user, ['ref_id' => 'SOCIAL-1', 'sku' => 'SOC-7', 'destination' => 'contoh_akun', 'quantity' => 333]);
        app(TransactionProcessor::class)->process($order->id);
        $this->assertSame('success', $order->refresh()->status);
        $op = ['mode' => 'social-status', 'directory' => $this->directory, 'response' => $response + [
            'reference' => $order->attempts()->sole()->supplier_ref_id, 'status' => 'partial', 'delivered_quantity' => 200, 'refunded_amount_idr' => 400,
        ]];
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $order->id)->lockForUpdate()->first();
        $first = $this->actor($op);
        $this->assertWaiting($first, 'row');
        // Pembaca kedua belum bisa mencapai baris transaksi: pembaca pertama masih memegang kunci pengiriman.
        $second = $this->actor($op);
        $this->assertWaiting($second, 'get_lock');
        $holder->commit();
        foreach ([$first, $second] as $child) {
            $this->assertSame(['ok', 0], $this->finish($child));
        }
        $this->assertSame(['success', 400, 439, 200, false], [$order->refresh()->status, $order->refunded_cost, $order->refunded_amount, $order->delivered_quantity, $order->needs_review]);
        $this->assertSame(98607, app(WalletService::class)->amount($user->id));
        $this->assertSame(['purchase', 'partial_refund'], BalanceMutation::where('reference_type', 'transaction')->where('reference_id', $order->id)->orderBy('id')->pluck('type')->all());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.partial_refunded')->where('subject_id', $order->id)->count());
    }

    private function supplier(callable $reply): void
    {
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function (Request $request, array $options) use ($reply) {
            if (isset($options['progress'])) {
                $options['progress'](0, 0, 1, 1);
            }
            $this->localPosts++;
            $body = $reply($this->order->attempts()->latest('id')->firstOrFail()->request);

            return $body === null ? Http::failedConnection()($request) : Http::response(['data' => $body]);
        }]);
    }

    private function success(array $request): array
    {
        return [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN, 'price' => 18800];
    }

    private function failed(array $request): array
    {
        return [...$request, 'status' => 'Gagal', 'rc' => '02'];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function stuck(string $kind): TransactionAttempt
    {
        $this->supplier(fn ($request) => $kind === 'ack' ? [...$request, 'status' => 'Pending', 'rc' => '03'] : null);
        $this->processor->process($this->order->id);
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertSame(['pending', true], [$this->order->refresh()->status, $this->order->needs_review]);

        return $this->order->attempts()->sole();
    }

    // Pesanan gagal yang refund-nya hilang (anomali ledger lama) untuk perbaikan manual admin.
    private function failedWithoutRefund(): void
    {
        $this->supplier(fn ($request) => $this->failed($request));
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $this->assertSame('failed', $this->order->refresh()->status);
        $this->ledger = app(LedgerInspection::class)->counts();
        $this->journalFixture('delete', fn () => DB::table('balance_mutations')->where('type', 'refund')->delete());
        Balance::where('user_id', $this->member->id)->update(['amount' => 500]);
    }

    private function counts(): array
    {
        return [
            'status' => $this->order->refresh()->status,
            'posts' => $this->localPosts + count(file($this->postsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)),
            'attempts' => TransactionAttempt::count(),
            'debits' => BalanceMutation::where('type', 'purchase')->count(),
            'refunds' => BalanceMutation::where('type', 'refund')->count(),
            'credits' => BalanceMutation::where('type', 'deposit')->count(),
            'finalizations' => Transaction::whereNotNull('finalized_at')->count(),
            'webhooks' => DB::table('webhook_deliveries')->count(),
            'balance' => Balance::where('user_id', $this->member->id)->value('amount'),
        ];
    }

    private function assertCounts(string $status, int $posts, int $attempts, int $refunds): void
    {
        $final = $status === 'pending' ? 0 : 1;
        $this->assertSame([
            'status' => $status, 'posts' => $posts, 'attempts' => $attempts, 'debits' => 1, 'refunds' => $refunds,
            'credits' => 1, 'finalizations' => $final, 'webhooks' => $final, 'balance' => $refunds ? 20000 : 500,
        ], $this->counts());
        $this->assertSame($this->ledger, app(LedgerInspection::class)->counts(), 'Konsistensi ledger');
    }

    // ---------------------------------------------------------------- skenario 1: dua admin bersamaan

    public static function adminPairs(): iterable
    {
        // Admin tunggal tidak dapat memilih hasil atau memindahkan dana. Refund hanya lewat dua admin.
        yield 'cek ulang dan tandai pada pesanan timeout ambigu' => ['timeout', 'check', 'flag'];
        yield 'dua cek ulang pada pesanan rc 03' => ['ack', 'check', 'check'];
    }

    #[DataProvider('adminPairs')]
    public function test_two_admins_acting_at_the_same_time_move_money_at_most_once(string $state, string $first, string $second): void
    {
        $this->stuck($state);
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $this->order->id)->lockForUpdate()->first();
        $children = [];
        foreach ([$first, $second] as $action) {
            $children[] = $this->actor(['mode' => 'admin', 'admin' => $this->admin()->id, 'order' => $this->order->id, 'action' => $action]);
        }
        // Keduanya sudah melewati validasi admin dan antre pada baris pesanan yang sama.
        foreach ($children as $child) {
            $this->assertWaiting($child, 'row');
        }
        $holder->commit();
        $results = array_map(fn ($child) => $this->finish($child), $children);
        $outcomes = array_column($results, 0);
        sort($outcomes);

        if ($state === 'timeout') {
            $this->assertSame(['ok', 'ok'], $outcomes);
            $this->assertCounts('pending', 1, 1, 0);
            $this->assertSame([0, 0], array_column($results, 1), 'Timeout tanpa rc 03 tidak dicek ulang otomatis');
            $this->assertTrue($this->order->needs_review);
        } else {
            $this->assertSame(['ok', 'ok'], $outcomes);
            $this->assertCounts('pending', 1, 1, 0);
            // Kedua cek ulang menjadwalkan referensi yang sama. Kunci job dan send_token menjamin satu POST per putaran.
            $this->assertSame([1, 1], array_column($results, 1));
        }
    }

    private function proposeRefund(?User $maker = null): int
    {
        return $this->propose($maker ?? $this->admin(), 'transaction.refund', $this->order->id, [], 'Refund data lama');
    }

    // Kode dihitung pemanggil sebelum penghalang dipasang, karena otp() menulis ke baris akun.
    private function approver(User $admin, int $id, string $otp): Process
    {
        return $this->actor(['mode' => 'approve', 'admin' => $admin->id, 'approval' => $id, 'otp' => $otp]);
    }

    public function test_excess_cost_two_checkers_settle_once(): void
    {
        $this->supplier(fn ($request) => [...$this->success($request), 'price' => 21000]);
        $this->processor->process($this->order->id);
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, ['note' => 'Konfirmasi selisih biaya']);
        $holder = $this->holder();
        $name = DigiflazzSendLock::name($this->order->id);
        $this->assertSame(1, (int) $holder->selectOne('select get_lock(?, 0) as held', [$name])->held);
        try {
            foreach ([$this->admin(), $this->admin()] as $checker) {
                $child = $this->approver($checker, $id, $this->otp($checker));
                $children[] = $child;
                $this->assertWaiting($child, 'session', $holder);
            }
            $callback = $this->actor(['mode' => 'callback', 'data' => $this->order->attempts()->sole()->raw_response]);
            $this->assertWaiting($callback, 'session', $holder);
        } finally {
            $holder->selectOne('select release_lock(?) as released', [$name]);
        }
        $this->assertSame('200', $this->finish($callback)[0]);
        $this->assertEqualsCanonicalizing(['24', 'ok'], array_map(fn ($child) => $this->finish($child)[0], $children));
        $this->assertCounts('success', 1, 1, 0);
        $this->assertSame(21000, $this->order->refresh()->cost);
        $this->assertSame(1, DB::table('approval_requests')->whereNotNull('executed_at')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.excess_cost_reconciled')->count());
    }

    public function test_two_checkers_approving_the_same_refund_move_money_once(): void
    {
        $this->failedWithoutRefund();
        $id = $this->proposeRefund();
        // Admin tunggal tidak bisa lagi refund langsung.
        $this->assertSame(['22', 0], $this->finish($this->actor(['mode' => 'admin', 'admin' => $this->admin()->id, 'order' => $this->order->id, 'action' => 'refund'])));
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('approval_requests')->where('id', $id)->lockForUpdate()->first();
        $children = [];
        for ($i = 0; $i < 2; $i++) {
            $checker = $this->admin();
            $children[] = $this->approver($checker, $id, $this->otp($checker));
        }
        foreach ($children as $child) {
            $this->assertWaiting($child, 'row');
        }
        $holder->commit();
        $outcomes = array_column(array_map(fn ($child) => $this->finish($child), $children), 0);
        sort($outcomes);
        $this->assertSame(['24', 'ok'], $outcomes);
        $this->assertCounts('failed', 1, 1, 1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'approval.approved')->count());
        $this->assertSame('approved', DB::table('approval_requests')->where('id', $id)->value('status'));
    }

    public function test_refund_proposal_is_refused_for_an_ambiguous_started_request_across_processes(): void
    {
        [, $token] = $this->startedWithoutResponse();
        $this->travel(16)->minutes();
        $this->processor->poll();
        try {
            $this->proposeRefund();
            $this->fail('Refund untuk permintaan yang mungkin sudah diterima pemasok harus ditolak.');
        } catch (H2hException $error) {
            $this->assertSame('22', $error->reason);
        }
        $this->assertCounts('pending', 1, 1, 0);
        $this->assertSame($token, $this->order->send_token);
    }

    // ---------------------------------------------------------------- skenario 2: callback terminal saat admin menunggu (H3)

    public static function waitingAdminActions(): iterable
    {
        yield 'cek ulang' => ['check', '22'];
        yield 'tandai' => ['flag', 'ok'];
    }

    #[DataProvider('waitingAdminActions')]
    public function test_admin_waiting_for_the_row_sees_the_terminal_callback_committed_before_it(string $action, string $expected): void
    {
        $attempt = $this->stuck('ack');
        $admin = $this->admin();
        $child = null;
        DB::listen(function ($query) use (&$child, $admin, $action) {
            // Tx2 (callback) sudah memegang baris pesanan. Tx1 (admin) mulai dan harus menunggu.
            if ($child === null && DB::transactionLevel() > 0 && str_contains(strtolower($query->sql), 'for update')
                && preg_match('/from [`"]?transactions[`"]? /', $query->sql)) {
                $child = false;
                $child = $this->actor(['mode' => 'admin', 'admin' => $admin->id, 'order' => $this->order->id, 'action' => $action]);
                $this->assertWaiting($child, 'row', $this->holder());
            }
        });
        $this->processor->callback($this->failed($attempt->request));
        $this->assertInstanceOf(Process::class, $child);
        [$result, $pushed] = $this->finish($child);
        // Admin melihat hasil final terbaru, bukan snapshot sebelum callback.
        $this->assertSame([$expected, 0], [$result, $pushed]);
        $this->assertCounts('failed', 1, 1, 1);
        $this->assertSame($expected === 'ok' ? 1 : 0, DB::table('audit_logs')->where('actor_id', $admin->id)->count());
    }

    public function test_stopped_sender_recovery_waiting_for_the_session_lock_settles_from_the_latest_evidence(): void
    {
        [$attempt, $token] = $this->startedWithoutResponse();
        $this->travel(16)->minutes();
        $child = null;
        DB::listen(function ($query) use (&$child, $token) {
            if ($child === null && DB::transactionLevel() > 0 && str_contains(strtolower($query->sql), 'for update')
                && preg_match('/from [`"]?transactions[`"]? /', $query->sql)) {
                $child = false;
                $child = $this->actor(['mode' => 'settle', 'trx_id' => $this->order->trx_id, 'token' => $token, 'admin' => $this->admin()->id]);
                $this->assertWaiting($child, 'session', $this->holder());
            }
        });
        // Callback sukses tiba selama pemulihan menunggu. Token masih dipegang: bukti disimpan, belum final.
        $this->processor->callback($this->success($attempt->request));
        $this->assertInstanceOf(Process::class, $child);
        $this->assertSame(['settled', 0], $this->finish($child));
        $this->assertCounts('success', 1, 1, 0);
        $this->assertSame([self::PLN, 18800, null], [$this->order->sn, $this->order->cost, $this->order->send_token]);
    }

    // ---------------------------------------------------------------- skenario 3: callback sesudah refund

    public function test_callbacks_after_refund_from_another_process_never_move_money(): void
    {
        $this->supplier(fn ($request) => $this->failed($request));
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->assertCounts('failed', 1, 1, 1);
        $this->assertSame(['200', 0], $this->finish($this->actor(['mode' => 'callback', 'data' => $this->failed($attempt->request)])));
        $this->assertSame(['200', 0], $this->finish($this->actor(['mode' => 'callback', 'data' => $this->success($attempt->request)])));
        $this->assertCounts('failed', 1, 1, 1);
        $this->assertNull($this->order->sn);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.conflict')->count());
    }

    // ---------------------------------------------------------------- skenario 4 dan 8: worker berhenti

    /** Worker anak mati sesudah pemasok menerima POST. */
    private function startedWithoutResponse(): array
    {
        $this->finish($this->actor([
            'mode' => 'process', 'order' => $this->order->id, 'posts' => $this->postsFile, 'die' => 'after-send', 'reply' => [],
        ]), 88);
        $attempt = $this->order->attempts()->sole();
        $this->assertSame(['started', 'pending', null], [$attempt->send_state, $attempt->result, $attempt->raw_response]);
        $this->assertNotNull($token = $this->order->refresh()->send_token);

        return [$attempt, $token];
    }

    public function test_stopped_worker_lease_races_poller_and_another_recovery(): void
    {
        [$attempt, $token] = $this->startedWithoutResponse();
        $this->travel(16)->minutes();
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $this->order->id)->lockForUpdate()->first();
        $op = ['mode' => 'settle', 'release' => true, 'trx_id' => $this->order->trx_id, 'token' => $token];
        $first = $this->actor($op + ['admin' => $this->admin()->id]);
        $this->assertWaiting($first, 'row');
        $poll = $this->actor(['mode' => 'poll']);
        $other = $this->actor($op + ['admin' => $this->admin()->id]);
        $holder->commit();
        $this->assertSame('settled', $this->finish($first)[0]);
        $this->finish($poll);
        $this->assertSame('refused', $this->finish($other)[0]);
        $this->processor->process($this->order->id);
        $this->assertCounts('pending', 1, 1, 0);
        $this->assertNull($this->order->send_token);
        $this->assertSame('started', $attempt->refresh()->send_state);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.lease_released']);
        $this->assertSame('200', $this->finish($this->actor(['mode' => 'callback', 'data' => $this->success($attempt->request)]))[0]);
        $this->assertCounts('success', 1, 1, 0);
    }

    public function test_callback_during_lease_recovery_settles_once(): void
    {
        [$attempt, $token] = $this->startedWithoutResponse();
        $this->travel(16)->minutes();
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $this->order->id)->lockForUpdate()->first();
        $child = $this->actor(['mode' => 'settle', 'release' => true, 'trx_id' => $this->order->trx_id, 'token' => $token, 'admin' => $this->admin()->id]);
        $this->assertWaiting($child, 'row');
        $callback = $this->actor(['mode' => 'callback', 'data' => $this->success($attempt->request)]);
        $this->assertWaiting($callback, 'session');
        $holder->commit();
        $this->assertSame('settled', $this->finish($child)[0]);
        $this->assertSame('200', $this->finish($callback)[0]);
        $this->assertCounts('success', 1, 1, 0);
    }

    public static function competingEvidenceActions(): iterable
    {
        yield 'callback' => [false];
        yield 'recovery ulang' => [true];
    }

    #[DataProvider('competingEvidenceActions')]
    public function test_callback_and_evidence_approval_are_serialized(bool $recovery): void
    {
        if ($recovery) {
            [$attempt, $token] = $this->startedWithoutResponse();
            $this->travel(16)->minutes();
            $op = ['mode' => 'settle', 'release' => true, 'trx_id' => $this->order->trx_id, 'token' => $token];
            $this->assertSame('settled', $this->finish($this->actor($op + ['admin' => $this->admin()->id]))[0]);
        } else {
            $attempt = $this->stuck('timeout');
        }
        $statement = ['status' => 'Sukses', 'customer_no' => $attempt->request['customer_no'], 'ref_id' => $attempt->supplier_ref_id];
        $id = $this->propose($this->admin(), 'transaction.evidence', $this->order->id, [
            'artifact' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
            'source' => 'provider_dashboard', 'reference' => 'TRX-DASHBOARD-1', 'observed_at' => now()->toDateTimeString(),
            'statement' => $statement + ['buyer_sku_code' => $attempt->request['buyer_sku_code']],
        ]);
        $checker = $this->admin();
        $this->assertNotNull(EvidenceArtifact::open($checker, $id));
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $this->order->id)->lockForUpdate()->first();
        $approval = $this->actor(['mode' => 'approve', 'approval' => $id, 'admin' => $checker->id, 'otp' => $this->otp($checker),
            'check' => $statement + ['method' => 'support_ticket', 'reference' => 'TIKET-77']]);
        $this->assertWaiting($approval, 'row');
        $other = $this->actor($recovery ? $op + ['admin' => $this->admin()->id]
            : ['mode' => 'callback', 'data' => $this->success($attempt->request)]);
        $this->assertWaiting($other, 'session');
        $holder->commit();
        $this->assertSame('ok', $this->finish($approval)[0]);
        $this->assertSame($recovery ? 'refused' : '200', $this->finish($other)[0]);
        $this->assertCounts('success', 1, 1, 0);
        $this->assertNull($this->order->sn);
        $this->assertSame('operator_transcription', $attempt->refresh()->trust);
    }

    public function test_retention_waits_for_delivery_and_only_prunes_the_old_event(): void
    {
        ApiCredential::query()->update(['webhook_url' => 'https://1.1.1.1/receive']);
        $this->supplier(fn ($request) => $this->success($request));
        $this->processor->process($this->order->id);
        $row = DB::table('webhook_deliveries')->sole();
        $old = now()->subYears(2);
        DB::table('webhook_deliveries')->insert([
            'transaction_id' => $this->order->id, 'event_id' => (string) Str::uuid(), 'url' => $row->url,
            'attempt' => 1, 'created_at' => $old, 'delivered_at' => $old, 'http_status' => 200,
        ]);
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('webhook_deliveries')->where('id', $row->id)->lockForUpdate()->first();
        $delivery = $this->actor(['mode' => 'hook', 'id' => $row->id, 'order' => $this->order->id,
            'event' => $row->event_id, 'log' => $this->postsFile, 'deliver' => true]);
        $this->assertWaiting($delivery, 'row');
        $prune = $this->actor(['mode' => 'prune']);
        $this->assertWaiting($prune, 'row');
        $holder->commit();
        $this->assertSame('delivered', $this->finish($delivery)[0]);
        $this->assertSame('pruned', $this->finish($prune)[0]);
        $remaining = DB::table('webhook_deliveries')->sole();
        $this->assertSame([$row->event_id, 'delivered'], [$remaining->event_id, $remaining->outcome]);
        $this->assertCount(1, file($this->postsFile));
    }

    public function test_resends_wait_for_delivery_and_do_not_schedule_a_duplicate(): void
    {
        ApiCredential::query()->update(['webhook_url' => 'https://1.1.1.1/receive']);
        $this->supplier(fn ($request) => $this->success($request));
        $this->processor->process($this->order->id);
        $row = DB::table('webhook_deliveries')->sole();
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('webhook_deliveries')->where('id', $row->id)->lockForUpdate()->first();
        $op = ['mode' => 'hook', 'id' => $row->id, 'order' => $this->order->id, 'event' => $row->event_id, 'log' => $this->postsFile];
        $delivery = $this->actor($op + ['deliver' => true]);
        $this->assertWaiting($delivery, 'row');
        $resends = [];
        foreach ([$this->admin(), $this->admin()] as $admin) {
            $resends[] = $this->actor($op + ['deliver' => false, 'admin' => $admin->id]);
        }
        $holder->commit();
        $this->finish($delivery);
        foreach ($resends as $child) {
            $this->assertSame('22', $this->finish($child)[0]);
        }
        $this->assertSame('delivered', DB::table('webhook_deliveries')->sole()->outcome);
        $this->assertCount(1, file($this->postsFile));
    }

    public function test_worker_stopped_after_provider_received_stays_in_review_until_provider_evidence(): void
    {
        [$attempt, $token] = $this->startedWithoutResponse();
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertSame(['refused', 0], $this->finish($this->actor(['mode' => 'settle', 'trx_id' => $this->order->trx_id, 'token' => $token, 'admin' => $this->admin()->id])));
        $this->assertSame(['ok', 0], $this->finish($this->actor(['mode' => 'admin', 'admin' => $this->admin()->id, 'order' => $this->order->id, 'action' => 'check'])));
        $this->assertSame(['22', 0], $this->finish($this->actor(['mode' => 'admin', 'admin' => $this->admin()->id, 'order' => $this->order->id, 'action' => 'refund'])));
        $this->assertCounts('pending', 1, 1, 0);
        $this->assertSame($token, $this->order->send_token);
        $this->assertTrue($this->order->needs_review);
        // Bukti pemasok tiba dari proses lain, lalu operator memulihkan dengan token yang sama.
        $this->assertSame(['200', 0], $this->finish($this->actor(['mode' => 'callback', 'data' => $this->success($attempt->request)])));
        $this->assertCounts('pending', 1, 1, 0);
        $this->assertSame(['settled', 0], $this->finish($this->actor(['mode' => 'settle', 'trx_id' => $this->order->trx_id, 'token' => $token, 'admin' => $this->admin()->id])));
        $this->assertCounts('success', 1, 1, 0);
        $this->assertSame([self::PLN, 18800], [$this->order->sn, $this->order->cost]);
        $this->assertSame(['refused', 0], $this->finish($this->actor(['mode' => 'settle', 'trx_id' => $this->order->trx_id, 'token' => $token, 'admin' => $this->admin()->id])));
        $this->assertCounts('success', 1, 1, 0);
    }

    public function test_worker_stopped_before_io_is_recovered_as_unsent_exactly_once(): void
    {
        $this->finish($this->actor([
            'mode' => 'process', 'order' => $this->order->id, 'posts' => $this->postsFile, 'die' => 'before-io', 'reply' => [],
        ]), 87);
        $attempt = $this->order->attempts()->sole();
        $this->assertSame(['reserved', 'pending'], [$attempt->send_state, $attempt->result]);
        $this->assertNotNull($this->order->refresh()->send_token);
        $this->travel(16)->minutes();
        // Dua pemulih bersamaan: poller induk memegang baris, admin anak menunggu.
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $this->order->id)->lockForUpdate()->first();
        $child = $this->actor(['mode' => 'admin', 'admin' => $this->admin()->id, 'order' => $this->order->id, 'action' => 'check']);
        $this->assertWaiting($child, 'row');
        $holder->commit();
        $this->processor->poll();
        $this->finish($child);
        $this->processor->poll();
        $this->assertCounts('failed', 0, 1, 1);
        $this->assertSame(['unsent', 'unsent'], [$attempt->refresh()->send_state, $attempt->result]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.unsent_recovered')->count());
        // Worker lama yang ternyata masih hidup memegang salinan upaya berstatus reserved.
        // Klaim atomiknya gagal, jadi ia tidak dapat lagi mengirim.
        $stale = clone $attempt;
        $stale->send_state = 'reserved';
        $stale->syncOriginalAttribute('send_state');
        $order = $this->order;
        $this->assertNull((fn () => $this->claimSend($order, $stale))->call($this->processor));
        $this->assertSame('unsent', $attempt->refresh()->send_state);
    }

    // ---------------------------------------------------------------- skenario 7: dua worker

    public function test_two_worker_processes_send_the_order_once(): void
    {
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $this->order->id)->lockForUpdate()->first();
        $children = [];
        for ($i = 0; $i < 2; $i++) {
            $children[] = $this->actor([
                'mode' => 'process', 'order' => $this->order->id, 'posts' => $this->postsFile,
                'reply' => ['status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN, 'price' => 18800],
            ]);
        }
        foreach ($children as $child) {
            $this->assertWaiting($child, 'row');
        }
        $holder->commit();
        foreach ($children as $child) {
            $this->assertSame(['done', 0], $this->finish($child));
        }
        $this->assertCounts('success', 1, 1, 0);
        $this->assertSame([self::PLN, 18800], [$this->order->sn, $this->order->cost]);
    }

    // ---------------------------------------------------------------- H4: admin dibekukan saat bertindak

    public static function freezeOutcomes(): iterable
    {
        yield 'pembekuan dikomit' => [true];
        yield 'pembekuan dibatalkan' => [false];
    }

    #[DataProvider('freezeOutcomes')]
    public function test_checker_frozen_while_refund_approval_waits_is_rejected_after_commit(bool $commit): void
    {
        $this->failedWithoutRefund();
        $id = $this->proposeRefund();
        $admin = $this->admin();
        $otp = $this->otp($admin);
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('users')->where('id', $admin->id)->update(['status' => 'frozen']);
        $child = $this->approver($admin, $id, $otp);
        $this->assertWaiting($child, 'row');
        $commit ? $holder->commit() : $holder->rollBack();
        [$result] = $this->finish($child);
        if ($commit) {
            $this->assertSame('13', $result);
            $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());
            $this->assertSame(0, DB::table('audit_logs')->where('actor_id', $admin->id)->count());
            $this->assertSame('pending', DB::table('approval_requests')->where('id', $id)->value('status'));
        } else {
            $this->assertSame('ok', $result);
            $this->assertCounts('failed', 1, 1, 1);
            $this->assertSame(1, DB::table('audit_logs')->where('actor_id', $admin->id)->where('action', 'approval.approved')->count());
        }
    }

    // ---------------------------------------------------------------- job antrean nyata, kunci cache bersama

    public function test_two_queue_workers_sharing_the_database_job_lock_send_once(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('transactions')->where('id', $this->order->id)->lockForUpdate()->first();
        $reply = ['status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN, 'price' => 18800];
        // Worker A memegang kunci job (cache_locks) dan antre pada baris pesanan.
        $first = $this->actor(['mode' => 'job', 'cache' => true, 'order' => $this->order->id, 'posts' => $this->postsFile, 'reply' => $reply]);
        $this->assertWaiting($first, 'row');
        $this->assertSame(1, DB::table('cache_locks')->where('key', 'like', '%'.ProcessTransaction::lockKey($this->order->id))->count());
        // Worker B selesai tanpa I/O selagi A masih menunggu: kunci job benar-benar dibagi lintas proses.
        $this->assertSame(['done', 0], $this->finish($this->actor(['mode' => 'job', 'cache' => true, 'order' => $this->order->id, 'posts' => $this->postsFile, 'reply' => $reply])));
        // Job cek ulang referensi yang tidak mendapat kunci dirilis ulang, bukan dibuang.
        $attemptless = $this->actor(['mode' => 'job', 'cache' => true, 'order' => $this->order->id, 'check' => 999999, 'posts' => $this->postsFile, 'reply' => $reply]);
        $this->assertSame(['released', 0], $this->finish($attemptless));
        $this->assertSame(0, count(file($this->postsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)));
        $holder->commit();
        $this->assertSame(['done', 0], $this->finish($first));
        $this->assertCounts('success', 1, 1, 0);
        $this->assertSame(0, DB::table('cache_locks')->count());
    }

    // ---------------------------------------------------------------- F-01: antrean GET_LOCK melewati 15 menit

    public function test_send_lock_contention_across_the_fifteen_minute_boundary_refunds_once_without_io(): void
    {
        $this->travelTo($this->order->created_at->copy()->addSeconds(899));
        $holder = $this->holder();
        $this->assertSame(1, (int) $holder->selectOne('select get_lock(?, 0) as held', [DigiflazzSendLock::name($this->order->id)])->held);
        $child = $this->actor(['mode' => 'process', 'order' => $this->order->id, 'posts' => $this->postsFile, 'reply' => [],
            'after_lock' => $this->order->created_at->copy()->addSeconds(901)->toDateTimeString()]);
        $this->assertWaiting($child, 'session', $holder);
        $attempt = $this->order->attempts()->sole();
        $this->assertSame(['reserved', 'pending'], [$attempt->send_state, $attempt->result]);
        $holder->selectOne('select release_lock(?) as released', [DigiflazzSendLock::name($this->order->id)]);
        $this->assertSame(['done', 0], $this->finish($child));
        $this->travelTo($this->order->created_at->copy()->addSeconds(901));
        $this->processor->poll();
        $this->assertCounts('failed', 0, 1, 1);
        $this->assertSame(['unsent', 'unsent', null], [$attempt->refresh()->send_state, $attempt->result, $this->order->send_token]);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'transaction.unsent_recovered')->count());
    }

    // ---------------------------------------------------------------- ronde 2: persetujuan, TOTP, refund dan antrean

    /** Kunci satu baris dari koneksi ketiga, mulai semua proses, pastikan antre, lalu lepas bersamaan. */
    private function race(string $table, int $id, array $starters): array
    {
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table($table)->where('id', $id)->lockForUpdate()->first();
        $children = array_map(fn ($start) => $start(), $starters);
        foreach ($children as $child) {
            $this->assertWaiting($child, 'row');
        }
        $holder->commit();

        return array_map(function ($child) {
            [$result] = $this->finish($child);

            return [$result, $this->rollbacks];
        }, $children);
    }

    public static function adminOrder(): iterable
    {
        yield 'ID pengaju lebih kecil' => [true];
        yield 'ID pengaju lebih besar' => [false];
    }

    #[DataProvider('adminOrder')]
    public function test_maker_proposing_again_while_the_checker_decides_never_deadlocks(bool $makerFirst): void
    {
        $this->failedWithoutRefund();
        [$low, $high] = [$this->admin(), $this->admin()];
        [$maker, $checker] = $makerFirst ? [$low, $high] : [$high, $low];
        $request = (string) Str::uuid();
        $id = $this->propose($maker, 'transaction.refund', $this->order->id, [], 'Refund data lama', $request);
        [$makerCode, $checkerCode] = [$this->otp($maker), $this->otp($checker)];
        $proposal = fn (string $requestId) => $this->actor(['mode' => 'propose', 'admin' => $maker->id, 'type' => 'transaction.refund',
            'target' => $this->order->id, 'reason' => 'Refund data lama', 'request' => $requestId, 'otp' => $makerCode]);

        // Jalur yang dulu berlawanan: pengaju mengunci target lalu persetujuan, pemeriksa sebaliknya.
        [$approved, $proposed] = $this->race('users', $maker->id, [
            fn () => $this->approver($checker, $id, $checkerCode), fn () => $proposal((string) Str::uuid()),
        ]);
        $this->assertSame(['ok', 0], $approved, 'Pemeriksa selesai tanpa transaksi yang dibatalkan atau dicoba ulang');
        // Pengajuan baru ditolak karena yang lama masih menunggu, atau karena dana sudah kembali.
        $this->assertContains($proposed[0], ['24', '22']);
        $this->assertSame(1, $proposed[1], 'Hanya pembatalan karena aturan bisnis, bukan kebuntuan');
        // Kiriman ulang dengan ID sama mengembalikan pengajuan yang sama, tanpa pengajuan kedua.
        $this->assertSame((string) $id, $this->finish($proposal($request))[0]);

        $this->assertCounts('failed', 1, 1, 1);
        $this->assertSame(['approved'], DB::table('approval_requests')->pluck('status')->all());
        $this->assertSame([1, 1], [DB::table('audit_logs')->where('action', 'approval.proposed')->count(),
            DB::table('audit_logs')->where('action', 'approval.approved')->count()]);
    }

    public function test_two_admins_approving_each_others_requests_lock_accounts_in_one_order(): void
    {
        [$a, $b] = [$this->admin(), $this->admin()];
        $other = User::factory()->create();
        $first = $this->propose($a, 'balance.adjust', $this->member->id, ['amount' => 100], 'Koreksi pertama');
        $second = $this->propose($b, 'balance.adjust', $other->id, ['amount' => 200], 'Koreksi kedua');
        [$codeA, $codeB] = [$this->otp($a), $this->otp($b)];
        $results = $this->race('users', $a->id, [fn () => $this->approver($b, $first, $codeB), fn () => $this->approver($a, $second, $codeA)]);
        $this->assertSame([['ok', 0], ['ok', 0]], $results);
        $this->assertSame([600, 200], [Balance::where('user_id', $this->member->id)->value('amount'), Balance::where('user_id', $other->id)->value('amount')]);
        $this->assertSame(2, BalanceMutation::where('type', 'adjustment')->count());
    }

    public function test_two_admin_resets_revoke_both_modes_once(): void
    {
        app(CredentialService::class)->issue($this->member, 'sandbox', [], null);
        $this->member->forceFill(['role' => 'admin', 'two_factor_confirmed_at' => now()])->save();
        $results = $this->race('users', $this->member->id, array_map(fn ($actor) => fn () => $this->actor([
            'mode' => 'reset-admin', 'admin' => $actor->id, 'target' => $this->member->id, 'otp' => $this->otp($actor),
        ]), [$this->admin(), $this->admin()]));
        $this->assertEqualsCanonicalizing(['13', 'reset'], array_column($results, 0));
        $this->assertSame(2, $this->member->apiCredentials()->whereNotNull('revoked_at')->count());
        foreach (['account.admin_credentials_revoked', 'account.two_factor_reset'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')->where('action', $action)->count());
        }
    }

    public static function promotionCodes(): iterable
    {
        yield 'tanpa OTP' => [false];
        yield 'OTP benar' => [true];
    }

    #[DataProvider('promotionCodes')]
    public function test_password_change_waiting_for_a_promotion_follows_the_committed_role(bool $valid): void
    {
        $user = User::factory()->create();
        $holder = $this->holder();
        $holder->beginTransaction();
        $holder->table('users')->where('id', $user->id)->update(['role' => 'admin',
            'two_factor_secret' => Crypt::encryptString(UserFactory::OTP_SECRET), 'two_factor_confirmed_at' => now()]);
        $child = $this->actor(['mode' => 'password', 'user' => $user->id,
            'otp' => $valid ? app(TwoFactorService::class)->code(UserFactory::OTP_SECRET, intdiv(now()->timestamp, 30)) : null]);
        $this->assertWaiting($child, 'row');
        $holder->commit();
        [$result] = $this->finish($child);

        // Anak membaca peran member sebelum promosi dikomit; keputusan tetap memakai baris terkunci.
        $this->assertSame(['member', $valid ? 'ok' : 'otp'], $result);
        $this->assertSame($valid, Hash::check('another-Strong1!', $user->fresh()->password));
        $this->assertSame($valid ? 0 : 1, DB::table('security_events')->where('user_id', $user->id)
            ->where('event', 'auth.two_factor_failed.account')->count());
        $this->assertSame($valid ? 1 : 0, DB::table('security_events')->where('user_id', $user->id)
            ->where('event', 'auth.admin_password_changed')->count());
    }

    public function test_two_processes_can_consume_the_same_recovery_code_only_once(): void
    {
        $admin = $this->admin();
        $admin->forceFill(['two_factor_recovery_codes' => [hash('sha256', 'ONCE'), hash('sha256', 'OTHER')]])->save();
        $start = fn () => $this->actor(['mode' => 'recovery', 'admin' => $admin->id, 'code' => 'ONCE']);
        $results = $this->race('users', $admin->id, [$start, $start]);
        $this->assertEqualsCanonicalizing(['ok', 'denied'], array_column($results, 0));
        $this->assertSame([hash('sha256', 'OTHER')], $admin->refresh()->two_factor_recovery_codes);
    }

    public function test_two_requests_with_the_same_totp_code_run_exactly_one_action(): void
    {
        $maker = $this->admin();
        $checker = $this->admin();
        $other = User::factory()->create();
        $ids = [$this->propose($maker, 'balance.adjust', $this->member->id, ['amount' => 100], 'Koreksi pertama'),
            $this->propose($maker, 'balance.adjust', $other->id, ['amount' => 100], 'Koreksi kedua')];
        $code = $this->otp($checker);
        $results = $this->race('users', $checker->id, array_map(fn ($id) => fn () => $this->approver($checker, $id, $code), $ids));
        $outcomes = array_column($results, 0);
        sort($outcomes);
        $this->assertSame(['13', 'ok'], $outcomes);
        $this->assertSame(1, BalanceMutation::where('type', 'adjustment')->count());
        $this->assertSame(1, DB::table('security_events')->where('event', 'auth.two_factor_failed.decision')->where('user_id', $checker->id)->count());
        $this->assertEqualsCanonicalizing(['approved', 'pending'], DB::table('approval_requests')->pluck('status')->all());
    }

    public function test_direct_wallet_refund_racing_an_approval_moves_money_once(): void
    {
        $this->failedWithoutRefund();
        $id = $this->proposeRefund();
        $checker = $this->admin();
        $otp = $this->otp($checker);
        $results = $this->race('approval_requests', $id, [
            fn () => $this->approver($checker, $id, $otp),
            fn () => $this->actor(['mode' => 'refund', 'order' => $this->order->id, 'approval' => $id]),
        ]);
        $this->assertSame('ok', $results[0][0]);
        // Belum disetujui (13) atau sudah dipakai (24). Tidak pernah memindahkan dana sendiri.
        $this->assertContains($results[1][0], ['13', '24']);
        $this->assertCounts('failed', 1, 1, 1);
    }

    public function test_two_direct_automatic_refund_callers_move_money_once(): void
    {
        $start = fn () => $this->actor(['mode' => 'fail-and-refund', 'order' => $this->order->id]);
        $outcomes = array_column($this->race('transactions', $this->order->id, [$start, $start]), 0);
        sort($outcomes);
        $this->assertSame(['final', 'ok'], $outcomes);
        $this->assertSame(['failed', 1, 20000], [$this->order->refresh()->status, BalanceMutation::where('type', 'refund')->count(),
            Balance::where('user_id', $this->member->id)->value('amount')]);
        $this->assertSame($this->ledger, app(LedgerInspection::class)->counts());
    }

    public function test_checker_waiting_for_the_order_sees_a_conflict_committed_before_it(): void
    {
        $this->failedWithoutRefund();
        $id = $this->proposeRefund();
        $checker = $this->admin();
        $otp = $this->otp($checker);
        $child = null;
        DB::listen(function ($query) use (&$child, $checker, $id, $otp) {
            // Callback sukses yang bertentangan memegang baris pesanan. Pemeriksa mulai dan menunggu.
            if ($child === null && DB::transactionLevel() > 0 && str_contains(strtolower($query->sql), 'for update')
                && preg_match('/from [`"]?transactions[`"]? /', $query->sql)) {
                $child = false;
                $child = $this->approver($checker, $id, $otp);
                $this->assertWaiting($child, 'row', $this->holder());
            }
        });
        $this->processor->callback($this->success($this->order->attempts()->sole()->request));
        $this->assertInstanceOf(Process::class, $child);
        // Snapshot lama akan melihat pesanan tanpa konflik dan mengembalikan dana.
        $this->assertSame(['24', 0], $this->finish($child));
        $this->assertSame([0, 500, 'pending'], [BalanceMutation::where('type', 'refund')->count(),
            Balance::where('user_id', $this->member->id)->value('amount'), DB::table('approval_requests')->where('id', $id)->value('status')]);
        $this->assertNotNull($this->order->refresh()->conflict_at);
    }

    public function test_persistent_database_worker_runs_a_released_check_job_again(): void
    {
        $this->supplier(fn ($request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->travelBack();
        // Worker memakai jam nyata: pesanan lewat 15 menit dan upaya terakhir lebih dari satu menit lalu.
        DB::table('transactions')->where('id', $this->order->id)->update(['created_at' => now()->subMinutes(16)]);
        DB::table('transaction_attempts')->where('id', $attempt->id)->update(['updated_at' => now()->subMinutes(2)]);
        config(['cache.stores.database.connection' => config('database.default'), 'cache.stores.database.lock_connection' => config('database.default')]);
        $lock = Cache::store('database')->lock(ProcessTransaction::lockKey($this->order->id), 90);
        $this->assertTrue($lock->get());
        Queue::fake()->except([ProcessTransaction::class]);
        ProcessTransaction::dispatch($this->order->id, $attempt->id)->onConnection('database')->onQueue('poller');
        $this->assertSame(1, DB::table('jobs')->count());

        $worker = $this->actor(['mode' => 'worker', 'cache' => true, 'jobs' => 2, 'order' => $this->order->id, 'posts' => $this->postsFile,
            'reply' => ['status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN, 'price' => 18800]]);
        $deadline = microtime(true) + 20;
        do {
            usleep(50000);
            $job = DB::table('jobs')->first();
        } while (! ($job && (int) $job->attempts === 1 && $job->reserved_at === null) && microtime(true) < $deadline);
        // Job yang sama dirilis dengan jeda 5 detik. Belum ada permintaan ke pemasok.
        $this->assertSame([1, null], [(int) $job->attempts, $job->reserved_at], $worker->getErrorOutput());
        $this->assertGreaterThan(time(), (int) $job->available_at);
        $this->assertSame('', file_get_contents($this->postsFile));
        $lock->release();

        [$runs] = $this->finish($worker);
        $this->assertSame([[1, 'released'], [2, 'done']], array_map(fn ($run) => array_slice($run, 0, 2), $runs));
        $this->assertSame($runs[0][2], $runs[1][2], 'Satu proses worker yang sama');
        $this->assertSame([0, 0], [DB::table('jobs')->where('queue', 'poller')->count(), DB::table('failed_jobs')->count()]);
        $this->assertCounts('success', 2, 1, 0);
        $this->assertCount(1, file($this->postsFile), 'Cek ulang mengirim tepat satu POST dengan referensi sama');
    }
}
