<?php

namespace Tests\Feature;

use App\Services\ApprovalService;
use App\Services\FinancialReport;
use App\Services\Suppliers\SupplierEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_mixed_cohorts_never_subtract_only_verified_cost_from_total_sales(): void
    {
        $this->settleWithTranscription($this->ambiguous(), 'Sukses');
        $since = now()->subHour();
        $verified = DB::transaction(function () {
            $other = $this->order->refresh()->replicate(['trx_id', 'ref_id', 'evidence_count']);
            $other->forceFill(['trx_id' => 'SIGNED', 'ref_id' => 'SIGNED', 'cost' => 18800, 'evidence_count' => 0])->save();
            $request = ['ref_id' => 'SIGN-1', 'customer_no' => $other->destination.$other->zone, 'buyer_sku_code' => 'ML86', 'max_price' => 19000];
            $reply = $this->success($request);
            $attempt = $other->attempts()->create([
                'supplier_product_id' => $other->supplier_product_id, 'supplier_ref_id' => 'SIGN-1',
                'request' => $request, 'raw_response' => $reply, 'send_state' => 'started', 'result' => 'success', 'trust' => SupplierEvidence::VERIFIED,
            ]);
            SupplierEvidence::record($other, $attempt, 'send', $reply, 'success');

            return $other;
        });
        // Catatan bebas yang menyerupai marker harga tidak boleh dipakai.
        $audit = function (int $id, string $action, array $after) {
            DB::table('audit_logs')->insert([
                'subject_type' => 'transaction', 'subject_id' => $id, 'action' => $action,
                'after' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        };
        $audit($verified->id, 'transaction.success_review', ['issues' => ['sn' => 'contact'], 'note' => 'price unverified']);
        foreach (['estimated' => 9000, 'unknown' => 8500, 'disputed' => 7500] as $category => $cost) {
            $id = DB::table('transactions')->insertGetId([
                'user_id' => $this->member->id, 'product_id' => $verified->product_id,
                'sku' => 'ML86', 'ref_id' => $category, 'trx_id' => $category, 'destination' => 'TEST',
                'environment' => 'live', 'mode' => 'production', 'status' => 'success',
                'price' => 10000, 'cost' => $cost, 'max_cost' => 9500, 'created_at' => now()->subMonth(),
                'finalized_at' => now()->subHour(),
            ]);
            if ($category === 'estimated') {
                $audit($id, 'transaction.success_review', ['issues' => ['price' => 'unverified']]);
            } elseif ($category === 'disputed') {
                $audit($id, 'transaction.conflict', ['rejected' => 'failed']);
            }
        }
        $s = $this->totals();
        $this->assertSame(69000, $s['revenue']);
        $this->assertSame([19500, 18800, 700], [$s['verifiedRevenue'], $s['verifiedCost'], $s['verifiedProfit']]);
        $this->assertEqualsWithDelta(3.58974, $s['margin'], 0.00001);
        $this->assertSame([49500, 4, 44000], [$s['unverifiedRevenue'], $s['unverifiedCount'], $s['exposure']]);
        $this->assertSame([29500, 28000, 1500], [$s['estimatedRevenue'], $s['estimatedCost'], $s['provisionalProfit']]);
        foreach (['verified', 'estimated', 'unknown', 'transcription', 'disputed'] as $key) {
            $this->assertSame(1, $s['counts'][$key]);
        }
        $this->assertSame($since->toDateTimeString(), $s['oldest']->toDateTimeString());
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

    public function test_queue_paginates_oldest_first_with_safe_fields_and_batched_queries(): void
    {
        $this->actingAs($this->member)->get('/admin/rekonsiliasi')->assertForbidden();
        $this->actingAs($this->admin());
        $this->get('/admin/rekonsiliasi?cost_page=0')->assertSessionHasErrors('cost_page');
        $this->get('/admin/rekonsiliasi?from=2026-02-01&until=2026-03-05')->assertSessionHasErrors('until');
        $rows = [];
        foreach (range(26, 1) as $i) {
            $rows[] = ['trx_id' => 'LEGACY-'.$i, 'ref_id' => 'private-ref-'.$i, 'user_id' => $this->member->id,
                'sku' => 'ML86', 'environment' => 'live', 'mode' => 'production', 'status' => 'success', 'cost' => 10000, 'price' => 15000,
                'max_cost' => 11000, 'product_id' => $this->order->product_id, 'sn' => 'PRIVATE-SERIAL',
                'destination' => 'PRIVATE-DEST', 'message' => 'PRIVATE-RESPONSE', 'finalized_at' => now()->subMinutes(27 - $i), 'created_at' => now()->subDays(50)];
        }
        DB::table('transactions')->insert($rows);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'supplier_evidence') || str_contains($query->sql, 'transaction_attempts') || str_contains($query->sql, 'audit_logs')) {
                $queries[] = $query->sql;
            }
        });
        $response = $this->get('/admin/rekonsiliasi?period=week')->assertOk()
            ->assertSeeText('Menutup tinjauan tidak otomatis memverifikasi biaya pemasok.')
            ->assertDontSee('PRIVATE-SERIAL')->assertDontSee('PRIVATE-DEST')->assertDontSee('PRIVATE-RESPONSE')->assertDontSee('private-ref-');
        $queue = $response->viewData('costQueue');
        $this->assertCount(25, $queue);
        $this->assertSame('LEGACY-1', $queue[0]->trx_id);
        $this->assertSame('LEGACY-25', $queue[24]->trx_id);
        $this->assertLessThanOrEqual(5, count($queries));
        $response->assertSee(route('admin.transactions.show', $queue[0]->id));
        $this->assertStringContainsString('period=week', $queue->nextPageUrl());
        $page = $this->get($queue->nextPageUrl())->assertOk()->viewData('costQueue');
        $this->assertCount(1, $page);
        $this->assertSame('LEGACY-26', $page[0]->trx_id);
    }

    public function test_queue_separates_held_pending_and_omits_verified_success(): void
    {
        $attempt = $this->ambiguous();
        $this->processor->callback($this->success($attempt->request, ['price' => 21000, 'sn' => 'RESTRICTED-SN']));
        $this->actingAs($this->admin())->get('/admin/rekonsiliasi?period=week')->assertOk()
            ->assertSeeText(['Pending di atas batas', 'Belum selesai'])->assertDontSee('RESTRICTED-SN')->assertDontSee($this->order->destination);
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, ['note' => 'Pemeriksaan tagihan']);
        $this->approve($this->admin(), $id);
        $this->assertCount(0, (new FinancialReport(['period' => 'week']))->queue());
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
