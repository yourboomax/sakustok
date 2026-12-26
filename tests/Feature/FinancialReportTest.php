<?php

namespace Tests\Feature;

use App\Services\ApprovalService;
use App\Services\FinancialReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\LiveOrderScenario;
use Tests\TestCase;

class FinancialReportTest extends TestCase
{
    use LiveOrderScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootScenario();
    }

    private function totals(): array
    {
        return (new FinancialReport(['period' => 'week']))->summary();
    }

    public function test_signed_cost_survives_sn_review_and_duplicate_but_not_conflict_or_damaged_chain(): void
    {
        $attempt = $this->succeedWith('客服 12345');
        $this->assertTrue($this->order->needs_review);
        $this->processor->callback($attempt->raw_response);
        $s = $this->totals();
        $this->assertSame([19500, 19500, 18800, 700, 0], [$s['revenue'], $s['verifiedRevenue'], $s['verifiedCost'], $s['verifiedProfit'], $s['unverifiedCount']]);
        $this->order->increment('evidence_count');
        $this->assertSame(1, $this->totals()['counts']['unknown']);
        $this->order->update(['conflict_at' => now()]);
        $this->assertSame(1, $this->totals()['counts']['disputed']);
    }

    public function test_unverified_price_marker_remains_after_review_closed(): void
    {
        $this->supplier(fn ($r) => $this->success($r, ['price' => null]));
        $this->processor->process($this->order->id);
        $this->order->update(['needs_review' => false]);
        $s = $this->totals();
        $this->assertSame(1, $s['counts']['estimated']);
        $this->assertSame(19500, $s['unverifiedRevenue']);
        $this->assertSame($this->order->cost, $s['estimatedCost']);
        $this->assertSame(19500 - $s['estimatedCost'], $s['provisionalProfit']);
        $this->assertSame(0, $s['verifiedProfit']);
        $this->assertNull($s['margin']);
    }

    public function test_operator_success_is_provisional(): void
    {
        $this->settleWithTranscription($this->ambiguous(), 'Sukses');
        $s = $this->totals();
        $this->assertSame(1, $s['counts']['transcription']);
        $this->assertSame(19500, $s['estimatedRevenue']);
        $this->assertSame(0, $s['verifiedCost']);
    }

    public function test_excess_is_pending_then_verified_at_loss_only_with_bound_execution(): void
    {
        $attempt = $this->ambiguous();
        $this->processor->callback($this->success($attempt->request, ['price' => 21000]));
        $s = $this->totals();
        $this->assertSame([1, 1, 0], [$s['pending'], $s['counts']['held'], $s['revenue']]);
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, ['note' => 'Pemeriksaan tagihan']);
        $this->approve($this->admin(), $id);
        $s = $this->totals();
        $this->assertSame(21000, $s['verifiedCost']);
        $this->assertSame(-1500, $s['verifiedProfit']);
        $this->assertEqualsWithDelta(-7.6923, $s['margin'], 0.001);
        $this->order->update(['price' => 20000]);
        $this->assertSame(1, $this->totals()['counts']['disputed']);
    }

    public function test_late_excess_or_price_conflict_cannot_keep_verified_cost(): void
    {
        $a = $this->succeedWith('SN123');
        $this->processor->callback([...$a->raw_response, 'price' => 21000]);
        $s = $this->totals();
        $this->assertSame(1, $s['counts']['disputed']);
        $this->assertSame(18800, $s['exposure']);
        $this->assertSame(0, $s['provisionalProfit']);
        $this->assertSame(0, $s['verifiedRevenue']);
    }

    public function test_legacy_success_is_unknown_and_failed_refund_pending_sandbox_do_not_add_sales(): void
    {
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertMoney('failed', 1);
        $this->assertSame(0, $this->totals()['revenue']);
        $this->order->update(['status' => 'success', 'mode' => 'sandbox']);
        $this->assertSame(0, $this->totals()['revenue']);
        $this->assertCount(0, $this->order->attempts);
        $this->order->update(['mode' => 'production']);
        $s = $this->totals();
        $this->assertSame(1, $s['counts']['unknown']);
        $this->assertSame(19500, $s['revenue']);
        $this->assertSame(0, $s['verifiedCost']);
    }

    public function test_finalized_at_half_open_day_and_presets_in_wib(): void
    {
        $this->travelTo(now('UTC')->setDate(2027, 3, 1)->setTime(17, 5));
        $this->order->update(['status' => 'success', 'finalized_at' => '2027-03-01 17:00:00']);
        foreach (['today' => 19500, 'yesterday' => 0, 'week' => 19500, 'month30' => 19500, 'month' => 19500, 'previous' => 0] as $period => $amount) {
            $this->assertSame($amount, (new FinancialReport(compact('period')))->summary()['revenue']);
        }
        $this->order->update(['finalized_at' => '2027-03-02 17:00:00']);
        $this->assertSame(0, (new FinancialReport)->summary()['revenue']);
        $this->assertSame('2027-02-28', (new FinancialReport(['period' => 'previous']))->until->toDateString());
        $this->expectException(ValidationException::class);
        new FinancialReport(['from' => '2027-01-01', 'until' => '2027-02-01']);
    }
}
