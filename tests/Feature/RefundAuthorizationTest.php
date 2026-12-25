<?php

namespace Tests\Feature;

use App\Models\BalanceMutation;
use App\Models\Transaction;
use App\Services\ApprovalGrant;
use App\Services\IntegrityKey;
use App\Services\Suppliers\SupplierEvidence;
use App\Services\WalletService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\LiveOrderScenario;
use Tests\RaceTestCase;

/**
 * Codex High 1: refund diperiksa di WalletService sendiri. Pemanggil langsung tidak dapat
 * melewati bukti, konflik, token kirim, debit asal, atau persetujuan dua admin.
 */
class RefundAuthorizationTest extends RaceTestCase
{
    use LiveOrderScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootScenario();
    }

    /**
     * Persetujuan refund yang sah, disetujui, dan belum dipakai. Di produksi keadaan ini hanya ada di
     * dalam transaksi ApprovalService. Di sini dibuat agar setiap syarat lain diuji sendiri-sendiri.
     */
    private function grant(): int
    {
        $id = $this->propose($this->admin(), 'transaction.refund', $this->order->id, [], 'Refund data lama');
        $values = [
            'status' => 'approved', 'approver_id' => $this->admin()->id, 'decision_request_id' => (string) Str::uuid(),
            'decision_reason' => 'Diperiksa', 'decision_check' => null,
            'approved_at' => now()->format('Y-m-d H:i:s'), 'decided_at' => now()->format('Y-m-d H:i:s'),
        ];
        $row = (object) [...(array) $this->approval($id), ...$values];
        DB::table('approval_requests')->where('id', $id)->update($values + ['decision_mac' => IntegrityKey::mac('approval.decision', ApprovalGrant::decisionFields($row))]);

        return $id;
    }

    private function refund(int $approvalId): Closure
    {
        return fn () => app(WalletService::class)->refund($this->order, $approvalId);
    }

    public function test_valid_grant_refunds_exactly_once(): void
    {
        $this->failedWithoutRefund();
        $id = $this->grant();
        $this->refund($id)();
        $this->assertMoney('failed', 1);
        $this->assertNotNull($this->approval($id)->executed_at);
        $this->assertRefused('24', $this->refund($id));
        $this->assertMoney('failed', 1);
    }

    public static function unmetConditions(): iterable
    {
        $attempt = fn (array $values) => function (self $test) use ($values) {
            $test->order->attempts()->create(['supplier_ref_id' => 'S-LAIN', 'request' => ['ref_id' => 'S-LAIN'], ...$values]);
        };
        $order = fn (array $values) => fn (self $test) => $test->order->update($values);
        yield 'pesanan masih pending' => [$order(['status' => 'pending']), '22'];
        yield 'pesanan sukses' => [$order(['status' => 'success']), '22'];
        yield 'token kirim aktif' => [$order(['send_token' => 'TOKEN']), '24'];
        yield 'konflik pemasok' => [$order(['conflict_at' => '2026-12-24 00:00:00']), '24'];
        yield 'upaya started ambigu' => [$attempt(['result' => 'pending', 'send_state' => 'started']), '24'];
        yield 'upaya lama tanpa send_state' => [$attempt(['result' => 'pending', 'send_state' => null]), '24'];
        yield 'upaya reserved' => [$attempt(['result' => 'pending', 'send_state' => 'reserved']), '24'];
        yield 'upaya ditulis gagal tanpa bukti bertanda tangan' => [$attempt(['result' => 'failed', 'send_state' => 'started',
            'raw_response' => ['ref_id' => 'S-LAIN', 'status' => 'Gagal', 'rc' => '02']]), '24'];
        yield 'upaya ditulis unsent padahal started' => [$attempt(['result' => 'unsent', 'send_state' => 'started']), '24'];
        yield 'transkripsi tanpa persetujuan' => [fn (self $test) => $test->order->attempts()->update(['trust' => SupplierEvidence::TRANSCRIPTION]), '24'];
        yield 'dana sudah kembali' => [fn (self $test) => BalanceMutation::create(['user_id' => $test->member->id, 'type' => 'refund', 'amount' => 0,
            'balance_after' => 500, 'reference_type' => 'transaction', 'reference_id' => $test->order->id]), '24'];
        yield 'debit asal milik nominal lain' => [fn (self $test) => $test->journalFixture('update', fn () => BalanceMutation::where('type', 'purchase')->update(['amount' => -1])), '24'];
        yield 'harga berubah sejak pengajuan' => [$order(['price' => 25000]), '22'];
        yield 'persetujuan kedaluwarsa' => [fn (self $test) => $test->travel(25)->hours(), '24'];
        yield 'persetujuan sudah dipakai' => [fn () => DB::table('approval_requests')->update(['executed_at' => now()]), '24'];
    }

    #[DataProvider('unmetConditions')]
    public function test_direct_refund_never_moves_money_when_a_condition_is_unmet(Closure $break, string $reason): void
    {
        $this->failedWithoutRefund();
        $id = $this->grant();
        $break($this);
        $before = [DB::table('balances')->get(), DB::table('balance_mutations')->get(), DB::table('approval_requests')->get()];
        $this->assertRefused($reason, $this->refund($id));
        // Saldo, mutasi, dan pemakaian persetujuan tidak berubah.
        $this->assertEquals($before, [DB::table('balances')->get(), DB::table('balance_mutations')->get(), DB::table('approval_requests')->get()]);
    }

    public function test_refund_is_refused_when_a_supplier_was_chosen_but_no_attempt_exists(): void
    {
        // Gagal tanpa upaya: tidak ada seller, lewat 15 menit.
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertMoney('failed', 1);
        $this->loseRefund();
        $id = $this->grant();
        $this->order->update(['supplier_product_id' => $this->order->product->sellers()->firstOrFail()->id]);
        $this->assertRefused('24', $this->refund($id));
        $this->assertMoney('failed', 0);
        $this->order->update(['supplier_product_id' => null]);
        $this->refund($id)();
        $this->assertMoney('failed', 1);
    }

    public function test_refund_needs_an_approval_of_the_same_type_and_target(): void
    {
        $this->failedWithoutRefund();
        // Belum diputuskan.
        $pending = $this->propose($this->admin(), 'transaction.refund', $this->order->id, [], 'Refund data lama');
        $this->assertRefused('13', $this->refund($pending));
        $this->assertRefused('13', $this->refund(999999));
        // Persetujuan koreksi saldo untuk target dengan angka ID yang sama tidak berlaku.
        $adjust = $this->propose($this->admin(), 'balance.adjust', $this->member->id, ['amount' => 1], 'Koreksi kecil');
        $this->approve($this->admin(), $adjust);
        $this->assertRefused('13', $this->refund($adjust));
        $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());
    }

    public static function automaticConditions(): iterable
    {
        yield 'upaya mungkin terkirim' => [fn (self $test) => $test->ambiguous()];
        yield 'token kirim aktif' => [fn (self $test) => $test->order->update(['send_token' => 'TOKEN'])];
        yield 'konflik pemasok' => [fn (self $test) => $test->order->update(['conflict_at' => now()])];
        yield 'supplier dipilih tanpa upaya' => [fn (self $test) => $test->order->update([
            'supplier_product_id' => $test->order->product->sellers()->firstOrFail()->id])];
        yield 'debit asal hilang' => [fn (self $test) => $test->journalFixture('update', fn () => BalanceMutation::where('type', 'purchase')->update(['type' => 'adjustment']))];
    }

    #[DataProvider('automaticConditions')]
    public function test_direct_automatic_refund_is_refused_without_proof(Closure $break): void
    {
        $break($this);
        $this->assertRefused('24', fn () => $this->failAndRefund($this->order));
        $this->assertSame(['pending', 0, 500], [$this->order->refresh()->status, BalanceMutation::where('type', 'refund')->count(),
            app(WalletService::class)->amount($this->member->id)]);
    }

    public function test_automatic_refund_ignores_final_orders_and_runs_once(): void
    {
        $this->assertTrue($this->failAndRefund($this->order));
        $this->assertMoney('failed', 1);
        $this->assertFalse($this->failAndRefund($this->order));
        $this->assertMoney('failed', 1);
        Transaction::whereKey($this->order->id)->update(['status' => 'success']);
        $this->assertFalse($this->failAndRefund($this->order));
        $this->assertMoney('success', 1);
    }

    public function test_failure_callback_on_a_conflicted_order_keeps_money_and_review(): void
    {
        // Upaya gagal final, tetapi pesanan membawa konflik. Dana ditahan dan pesanan tidak ditutup.
        $attempt = $this->ambiguous();
        $this->order->update(['conflict_at' => now()]);
        $this->processor->callback($this->failure($attempt->request));
        $this->processor->poll();
        $this->processor->poll();
        $this->assertMoney('pending', 0);
        $this->assertTrue($this->order->needs_review);
    }
}
