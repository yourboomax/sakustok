<?php

namespace Tests;

use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\CredentialService;
use App\Services\EvidenceArtifact;
use App\Services\H2hException;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Satu pesanan mode live dengan pemasok palsu: saldo 20.000, harga 19.500. Semua HTTP dipalsukan.
 */
trait LiveOrderScenario
{
    protected const PLN = 'Token: 1234-5678-9012-3456-7890/BUDI SANTOSO/R1/1300VA/25,5 kWh';

    protected User $member;

    protected Transaction $order;

    protected TransactionProcessor $processor;

    protected array $posts = [];

    protected function bootScenario(): void
    {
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
        Queue::fake();
    }

    /** @param Closure(array): ?array $reply null berarti koneksi putus sesudah permintaan terkirim. */
    protected function supplier(Closure $reply): void
    {
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function (Request $request, array $options) use ($reply) {
            if (isset($options['progress'])) {
                $options['progress'](0, 0, 1, 1);
            }
            $this->posts[] = $request->data();
            $body = $reply($this->order->attempts()->latest('id')->firstOrFail()->request);

            return $body === null ? Http::failedConnection()($request) : Http::response(['data' => $body]);
        }]);
    }

    protected function success(array $request, array $extra = []): array
    {
        return [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => self::PLN, 'price' => 18800, ...$extra];
    }

    protected function failure(array $request): array
    {
        return [...$request, 'status' => 'Gagal', 'rc' => '02'];
    }

    protected function admin(array $attributes = []): User
    {
        return User::factory()->create(['role' => 'admin', ...$attributes]);
    }

    /** Pesanan sukses dengan SN mentah tertentu dari pemasok. */
    protected function succeedWith(mixed $sn): TransactionAttempt
    {
        $this->supplier(fn ($request) => $this->success($request, ['sn' => $sn]));
        $this->processor->process($this->order->id);
        $this->assertSame('success', $this->order->refresh()->status);

        return $this->order->attempts()->sole();
    }

    /** Permintaan mungkin diterima pemasok, respons hilang, sudah lewat 15 menit. */
    protected function ambiguous(): TransactionAttempt
    {
        $this->supplier(fn () => null);
        $this->processor->process($this->order->id);
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertSame(['pending', true], [$this->order->refresh()->status, $this->order->needs_review]);

        return $this->order->attempts()->sole();
    }

    /** Pesanan gagal dengan bukti sah, tetapi baris refund-nya hilang (anomali ledger lama). */
    protected function failedWithoutRefund(): TransactionAttempt
    {
        $this->supplier(fn ($request) => $this->failure($request));
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $this->assertMoney('failed', 1);
        $this->loseRefund();

        return $this->order->attempts()->sole();
    }

    protected function loseRefund(): void
    {
        $this->journalFixture('delete', fn () => BalanceMutation::where('type', 'refund')->delete());
        Balance::where('user_id', $this->member->id)->update(['amount' => 500]);
    }

    protected function assertMoney(string $status, int $refunds): void
    {
        $this->assertSame([$status, 1, $refunds, 1, $refunds ? 20000 : 500], [
            $this->order->refresh()->status, BalanceMutation::where('type', 'purchase')->count(),
            BalanceMutation::where('type', 'refund')->count(), BalanceMutation::where('type', 'deposit')->count(),
            Balance::where('user_id', $this->member->id)->value('amount'),
        ]);
    }

    protected function assertRefused(string $reason, Closure $action): void
    {
        try {
            $action();
        } catch (H2hException $error) {
            $this->assertSame($reason, $error->reason, $error->getMessage());

            return;
        }
        $this->fail('Tindakan harus ditolak dengan kode '.$reason.'.');
    }

    protected function audits(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    protected function approval(int $id): object
    {
        return DB::table('approval_requests')->where('id', $id)->first();
    }

    /** Masukan bukti alternatif yang lengkap untuk satu upaya. */
    protected function evidenceInput(TransactionAttempt $attempt, string $status, array $change = []): array
    {
        return [
            // PNG 1x1 yang sah.
            'artifact' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
            'source' => 'provider_dashboard', 'reference' => 'TRX-DASHBOARD-1', 'observed_at' => now()->toDateTimeString(),
            'statement' => [...array_intersect_key($attempt->request, array_flip(['ref_id', 'customer_no', 'buyer_sku_code'])), 'status' => $status],
            ...$change,
        ];
    }

    protected function evidenceCheck(TransactionAttempt $attempt, string $status, array $change = []): array
    {
        return ['method' => 'support_ticket', 'reference' => 'TIKET-77', 'ref_id' => $attempt->supplier_ref_id,
            'customer_no' => $attempt->request['customer_no'], 'status' => $status, ...$change];
    }

    protected function proposeEvidence(User $maker, TransactionAttempt $attempt, string $status): int
    {
        return $this->propose($maker, 'transaction.evidence', $this->order->id, $this->evidenceInput($attempt, $status), 'Dicocokkan di dashboard');
    }

    /** Dua admin menyelesaikan pesanan ambigu dengan transkripsi. */
    protected function settleWithTranscription(TransactionAttempt $attempt, string $status): int
    {
        $id = $this->proposeEvidence($this->admin(), $attempt, $status);
        $checker = $this->admin();
        $this->assertNotNull(EvidenceArtifact::open($checker, $id));
        $this->assertSame('approved', $this->approve($checker, $id, check: $this->evidenceCheck($attempt, $status)));

        return $id;
    }

    /** Keputusan pemeriksa dengan kode TOTP tertentu, tanpa pembantu yang mengatur ulang langkah terakhir. */
    protected function decideWithCode(User $checker, int $id, string $code): string
    {
        return app(ApprovalService::class)->approve($checker, $id, (string) Str::uuid(), 'Diperiksa admin kedua', $code);
    }
}
