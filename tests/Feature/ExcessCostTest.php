<?php

namespace Tests\Feature;

use App\Actions\MemberPanel;
use App\Models\TransactionAttempt;
use App\Services\ApprovalGrant;
use App\Services\ApprovalService;
use App\Services\FinancialReport;
use App\Services\Suppliers\SupplierEvidence;
use App\Services\TransactionProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\LiveOrderScenario;
use Tests\TestCase;

class ExcessCostTest extends TestCase
{
    use LiveOrderScenario, RefreshDatabase;

    private const NOTE = ['note' => 'Selisih dikonfirmasi melalui tiket pemasok'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootScenario();
    }

    private function hold(string $sn = 'GAME-123'): array
    {
        $attempt = $this->ambiguous();
        $reply = $this->success($attempt->request, ['price' => 21000, 'sn' => $sn]);
        $this->processor->callback($reply);
        $this->assertMoney('pending', 0);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(['success', SupplierEvidence::VERIFIED], [$attempt->refresh()->result, $attempt->trust]);
        $this->assertNull($this->order->memberSn());
        $this->assertDatabaseCount('webhook_deliveries', 0);

        return $reply;
    }

    public static function providerPrices(): iterable
    {
        yield 'integer satu' => [1, 1];
        yield 'integer biasa' => [18800, 18800];
        yield 'string biasa' => ['18800', 18800];
        yield 'integer maksimum' => [999_999_999_999_999, 999_999_999_999_999];
        yield 'string maksimum' => ['999999999999999', 999_999_999_999_999];
        yield 'integer maksimum + 1' => [1_000_000_000_000_000, null];
        yield 'string maksimum + 1' => ['1000000000000000', null];
        yield 'PHP_INT_MAX' => [PHP_INT_MAX, null];
        yield 'string PHP_INT_MAX' => [(string) PHP_INT_MAX, null];
        yield 'melebihi integer' => ['99999999999999999999999', null];
        yield 'float besar' => [1.0E+23, null];
        yield 'nol' => [0, null];
        yield 'string nol' => ['0', null];
        yield 'integer negatif' => [-1, null];
        yield 'string negatif' => ['-1', null];
        yield 'float' => [18800.0, null];
        yield 'desimal string' => ['18800.00', null];
        yield 'kosong' => ['', null];
        yield 'nol di depan' => ['018800', null];
        yield 'eksponen' => ['1e3', null];
        yield 'tanda plus' => ['+18800', null];
        yield 'spasi' => [' 18800', null];
        yield 'baris baru' => ["18800\n", null];
        yield 'pemisah ribuan' => ['18.800', null];
        yield 'bukan angka' => ['mahal', null];
        yield 'boolean' => [true, null];
        yield 'array' => [[18800], null];
        yield 'null' => [null, null];
    }

    #[DataProvider('providerPrices')]
    public function test_provider_price_has_one_ceiling_for_integer_and_string(mixed $input, ?int $expected): void
    {
        $method = new ReflectionMethod(TransactionProcessor::class, 'providerPrice');
        $this->assertSame($expected, $method->invoke(null, $input));
    }

    public static function jsonPrices(): iterable
    {
        yield 'integer maksimum' => ['999999999999999', true];
        yield 'string maksimum' => ['"999999999999999"', true];
        yield 'integer maksimum + 1' => ['1000000000000000', false];
        yield 'string maksimum + 1' => ['"1000000000000000"', false];
        yield 'integer PHP_INT_MAX' => ['9223372036854775807', false];
        yield 'integer melebihi PHP_INT_MAX' => ['99999999999999999999', false];
    }

    #[DataProvider('jsonPrices')]
    public function test_callback_price_ceiling_applies_to_json_numbers_and_strings(string $json, bool $verified): void
    {
        $attempt = $this->ambiguous();
        $reply = $this->success($attempt->request, ['price' => json_decode($json), 'sn' => 'GAME-123']);
        $estimate = $this->order->cost;
        $this->processor->callback($reply);
        $this->order->refresh();
        if ($verified) {
            // Harga sah di atas batas: ditahan untuk rekonsiliasi dua admin seperti biasa.
            $this->assertMoney('pending', 0);
            $snapshot = DB::transaction(fn () => $this->processor->excessCost($this->order, self::NOTE['note']));
            $this->assertSame(999_999_999_999_999, $snapshot['actual_cost']);
        } else {
            // Tidak terverifikasi: bukan biaya aktual, estimasi dipertahankan dan ditinjau.
            $this->assertMoney('success', 0);
            $this->assertNull(DB::transaction(fn () => $this->processor->excessCost($this->order, self::NOTE['note'])));
        }
        $this->assertSame($estimate, $this->order->cost);
        $this->assertTrue($this->order->needs_review);
        $this->assertSame(500, (int) DB::table('balance_mutations')->where('user_id', $this->member->id)->sum('amount'));
    }

    public static function boundaries(): iterable
    {
        yield [-1];
        yield [0];
    }

    #[DataProvider('boundaries')]
    public function test_normal_success_includes_limit(int $delta): void
    {
        $price = $this->order->max_cost + $delta;
        $this->supplier(fn ($request) => $this->success($request, ['price' => $price]));
        $this->processor->process($this->order->id);
        $this->assertMoney('success', 0);
        $this->assertSame($price, $this->order->cost);
        $this->assertFalse($this->order->needs_review);
    }

    public function test_exact_grant_releases_once_and_preserves_ledger(): void
    {
        $reply = $this->hold();
        $maker = $this->admin();
        $checker = $this->admin();
        $proposal = (string) Str::uuid();
        $decision = (string) Str::uuid();
        $submit = fn ($input) => $this->propose($maker, ApprovalService::EXCESS, $this->order->id, $input, requestId: $proposal);
        $id = $submit(self::NOTE);
        $this->assertSame($id, $submit(self::NOTE));
        $this->assertRefused('24', fn () => $submit(['note' => 'Perubahan isi']));
        $this->assertRefused('13', fn () => $this->approve($maker, $id));
        $this->assertRefused('13', fn () => $this->approve($this->admin(['two_factor_confirmed_at' => null]), $id));
        $this->assertRefused('23', fn () => $this->approve($checker, $id, check: ['actual_cost' => 1]));
        $payload = ApprovalGrant::payload($this->approval($id));
        $this->assertSame([21000, 19500, -1500, 1500, $reply['ref_id']], [$payload['actual_cost'], $payload['sale_price'], $payload['margin'], $payload['loss'], $payload['supplier_ref']]);
        $this->processor->callback($reply);
        $this->assertNull($this->order->refresh()->memberSn());
        $this->assertNull($this->approval($id)->executed_at);
        $this->assertSame('approved', $this->approve($checker, $id, decisionId: $decision));
        $this->assertSame('approved', $this->approve($checker, $id, decisionId: $decision));
        $this->assertRefused('24', fn () => $this->approve($checker, $id, 'Alasan diubah', $decision));
        $this->assertTrue(ApprovalGrant::executed($id, ApprovalService::EXCESS, $this->order->id));
        $this->assertRefused('24', fn () => DB::transaction(fn () => $this->processor->reconcileExcessCost($this->order, $checker, $id)));
        $this->processor->callback($reply);
        $this->assertMoney('success', 0);
        $this->assertSame([21000, 19500, 'GAME-123'], [$this->order->cost, $this->order->price, $this->order->memberSn()]);
        $this->assertSame(500, (int) DB::table('balance_mutations')->where('user_id', $this->member->id)->sum('amount'));
        $event = DB::table('webhook_deliveries')->sole();
        $body = json_decode(Crypt::decryptString($event->payload), true)['body'];
        $this->assertSame($this->order->memberData(), json_decode($body, true)['data']);
        $audit = DB::table('audit_logs')->where('action', 'transaction.excess_cost_reconciled')->sole();
        $this->assertSame($checker->id, $audit->actor_id);
        $this->assertSame(1500, json_decode($audit->after, true)['loss']);
        $this->assertSame(1, $this->audits('approval.approved'));
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
    }

    public function test_member_polling_verifies_the_consumed_cost_grant_and_exact_serial(): void
    {
        $this->hold();
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $poll = fn () => app(MemberPanel::class)->orderStatuses($this->member, [$this->order->id])[0]['sn'];
        $this->assertNull($poll());
        $this->order->sn = 'GAME-123';
        $this->assertNull($this->order->memberSn());
        $this->approve($this->admin(), $id);
        $this->assertSame('GAME-123', $poll());
        $this->assertSame($id, $this->order->refresh()->sn_approval_id);
        $this->order->sn = 'OTHER';
        $this->assertNull($this->order->memberSn());
        $this->order->update(['sn_approval_id' => null, 'sn_release_hash' => null]);
        $this->assertNull($poll());
    }

    public function test_audit_failure_rolls_back_cost_grant_serial_and_webhook(): void
    {
        $this->hold();
        $cost = $this->order->cost;
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $checker = $this->admin();
        DB::connection()->beforeExecuting(function ($sql, $bindings) {
            if (str_contains($sql, 'audit_logs') && in_array('transaction.excess_cost_reconciled', $bindings, true)) {
                throw new \RuntimeException('audit gagal');
            }
        });
        try {
            $this->approve($checker, $id);
            $this->fail('Harus dibatalkan.');
        } catch (\RuntimeException $error) {
            $this->assertSame('audit gagal', $error->getMessage());
        }
        $this->assertMoney('pending', 0);
        $this->assertSame([$cost, null, null, null], [$this->order->cost, $this->order->sn, $this->order->sn_approval_id, $this->order->sn_release_hash]);
        $this->assertSame('pending', $this->approval($id)->status);
        $this->assertNull($this->approval($id)->executed_at);
        $this->assertNull($checker->refresh()->two_factor_last_step);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_admin_form_shows_loss_and_accepts_no_price_override(): void
    {
        $this->hold();
        $maker = $this->admin();
        $input = self::NOTE + ['type' => ApprovalService::EXCESS, 'request_id' => (string) Str::uuid(),
            'reason' => 'Tagihan pemasok diperiksa', 'password' => 'password', 'otp' => $this->otp($maker)];
        $url = route('admin.approvals.store', $this->order);
        $this->actingAs($maker)->post($url, $input + ['actual_cost' => 1])->assertSessionHasErrors('actual_cost');
        $this->post($url, $input)->assertSessionHasNoErrors();
        $checker = $this->admin();
        $this->actingAs($checker)->get(route('admin.approvals.index'))->assertOk()->assertSee('kerugian Rp1500');
        $this->approvePendingAs($checker)->assertSessionHasNoErrors();
        $this->assertMoney('success', 0);
    }

    public function test_suspicious_sn_requires_an_independent_release(): void
    {
        $this->hold('081234567890');
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $this->approve($this->admin(), $id);
        $this->assertNull($this->order->refresh()->memberSn());
        $this->assertDatabaseCount('webhook_deliveries', 1);
        $release = $this->propose($this->admin(), 'transaction.release_sn', $this->order->id);
        $this->approve($this->admin(), $release);
        $this->assertSame('081234567890', $this->order->refresh()->memberSn());
    }

    public static function changes(): iterable
    {
        foreach (['anchor', 'negative', 'malformed', 'sku', 'buyer', 'different_price', 'max_cost', 'transcription'] as $change) {
            yield $change => [$change];
        }
    }

    #[DataProvider('changes')]
    public function test_revalidates_locked_evidence(string $change): void
    {
        $reply = $this->hold();
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $attempt = $this->order->attempts()->sole();
        match ($change) {
            'anchor' => $this->order->increment('evidence_count'),
            'buyer' => config(['h2h.username' => 'buyer-b']),
            'sku' => $attempt->update(['request' => [...$attempt->request, 'buyer_sku_code' => 'OTHER']]),
            'different_price' => $this->processor->callback([...$reply, 'price' => 22000]),
            'max_cost' => $this->order->update(['max_cost' => $this->order->max_cost + 1]),
            'transcription' => $attempt->update(['trust' => SupplierEvidence::TRANSCRIPTION]),
            default => $attempt->update(['raw_response' => [...$reply, 'price' => $change === 'negative' ? -1 : '21000.99']]),
        };
        $this->assertRefused('22', fn () => $this->approve($this->admin(), $id));
        $this->assertNull($this->approval($id)->executed_at);
        $this->assertMoney('pending', 0);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_rejection_and_expiry_keep_review_and_require_new_request(): void
    {
        $this->hold();
        $maker = $this->admin();
        $this->assertRefused('22', fn () => $this->propose($maker, ApprovalService::EXCESS, $this->order->id, self::NOTE + ['actual_cost' => 1]));
        $id = $this->propose($maker, ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $this->assertSame('rejected', $this->reject($this->admin(), $id));
        $this->assertSame('Ditolak admin kedua', $this->approval($id)->decision_reason);
        $new = $this->propose($maker, ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $this->assertNotSame($id, $new);
        $this->travel(24)->hours();
        $this->assertRefused('24', fn () => $this->approve($this->admin(), $new));
        $this->assertSame('expired', $this->approval($new)->status);
        $this->processor->process($this->order->id);
        $this->assertMoney('pending', 0);
        $this->assertTrue($this->order->needs_review);
        $this->assertNull($this->order->memberSn());
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertCount(1, $this->posts);
    }

    /**
     * Upaya pertama gagal dengan bukti sah, upaya kedua sukses dengan harga di atas batas.
     *
     * @return array{0: TransactionAttempt, 1: TransactionAttempt}
     */
    private function holdAfterFailover(): array
    {
        $seller = DB::table('supplier_products')->where('id', DB::table('supplier_products')->where('buyer_sku_code', 'DEMO-ML86')->value('id'))->first();
        DB::table('supplier_products')->insert([...array_diff_key((array) $seller, ['id' => 1]), 'buyer_sku_code' => 'DEMO-ML86-B', 'priority' => $seller->priority + 1]);
        $this->supplier(fn ($request) => count($this->posts) === 1 ? $this->failure($request) : $this->success($request, ['price' => 21000, 'sn' => 'GAME-123']));
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $this->assertMoney('pending', 0);
        $attempts = $this->order->attempts()->oldest('id')->get();
        $this->assertSame(['failed', 'success'], $attempts->pluck('result')->all());

        return [$attempts[0], $attempts[1]];
    }

    /** Callback susulan untuk upaya lama, dari akun pemasok lain atau sesudah 89 hari. */
    private function rejectedCallback(TransactionAttempt $attempt, string $classification): void
    {
        if ($classification === 'expired') {
            $this->travel(90)->days();
            $this->processor->callback($this->failure($attempt->request));
        } else {
            config(['h2h.username' => 'buyer-b']);
            $this->processor->callback($this->failure($attempt->request));
            config(['h2h.username' => 'buyer-a']);
        }
        $this->assertDatabaseHas('supplier_evidence', ['transaction_attempt_id' => $attempt->id, 'classification' => $classification]);
    }

    private function reportState(): array
    {
        $report = new FinancialReport(['from' => $this->order->created_at->timezone('Asia/Jakarta')->toDateString(),
            'until' => $this->order->created_at->timezone('Asia/Jakarta')->toDateString()]);

        return [array_filter($report->summary()['counts']), collect($report->queue()->items())->pluck('state')->all()];
    }

    public static function rejectedClassifications(): iterable
    {
        yield 'akun pemasok lain' => ['buyer_mismatch'];
        yield 'bukti kedaluwarsa' => ['expired'];
    }

    #[DataProvider('rejectedClassifications')]
    public function test_rejected_evidence_on_prior_attempt_blocks_reconciliation(string $classification): void
    {
        [$first] = $this->holdAfterFailover();
        $this->rejectedCallback($first, $classification);
        $this->assertNull(DB::transaction(fn () => $this->processor->excessCost($this->order->refresh(), self::NOTE['note'])));
        $this->assertRefused('22', fn () => $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE));
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertMoney('pending', 0);
        // Pesanan tetap pending pada hitungan uang, tetapi antrean menandainya sengketa.
        $this->assertSame([['held' => 1], ['disputed']], $this->reportState());
    }

    #[DataProvider('rejectedClassifications')]
    public function test_existing_grant_cannot_bypass_rejected_prior_evidence(string $classification): void
    {
        [$first] = $this->holdAfterFailover();
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $this->rejectedCallback($first, $classification);
        // Pengajuan lama kedaluwarsa sesudah 90 hari; keduanya tidak boleh menjalankan rekonsiliasi.
        $this->assertRefused($classification === 'expired' ? '24' : '22', fn () => $this->approve($this->admin(), $id));
        $this->assertNull($this->approval($id)->executed_at);
        $this->assertMoney('pending', 0);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_clean_prior_attempt_reconciles_and_other_orders_do_not_interfere(): void
    {
        $this->holdAfterFailover();
        DB::transaction(function () {
            $other = $this->order->refresh()->replicate(['trx_id', 'ref_id', 'evidence_count']);
            $other->forceFill(['trx_id' => 'OTHER', 'ref_id' => 'OTHER', 'evidence_count' => 0])->save();
            SupplierEvidence::record($other, null, 'callback', ['ref_id' => 'OTHER'], 'buyer_mismatch');
            SupplierEvidence::record($other, null, 'callback', ['ref_id' => 'OTHER'], 'expired');
        });
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $this->assertSame('approved', $this->approve($this->admin(), $id));
        $this->assertMoney('success', 0);
        [$counts] = $this->reportState();
        $this->assertSame(1, $counts['verified']);
    }

    #[DataProvider('rejectedClassifications')]
    public function test_rejected_evidence_after_reconciliation_is_reported_as_disputed(string $classification): void
    {
        [$first] = $this->holdAfterFailover();
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, self::NOTE);
        $this->approve($this->admin(), $id);
        $this->assertSame([['verified' => 1], []], $this->reportState());
        $this->rejectedCallback($first, $classification);
        $this->assertSame([['disputed' => 1], ['disputed']], $this->reportState());
    }
}
