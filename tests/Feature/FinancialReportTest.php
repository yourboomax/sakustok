<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Services\ApprovalGrant;
use App\Services\ApprovalService;
use App\Services\FinancialReport;
use App\Services\IntegrityKey;
use App\Services\Suppliers\SupplierEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

    private function debit(int $transactionId, int $price): void
    {
        DB::table('balance_mutations')->insert([
            'user_id' => $this->member->id, 'type' => 'purchase', 'amount' => -$price, 'balance_after' => 0,
            'reference_type' => 'transaction', 'reference_id' => $transactionId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Pesanan sukses tambahan dengan bukti bertanda tangan yang sah. $debit null berarti tanpa debit dompet. */
    private function signed(string $ref, ?int $debit = 19500, int $price = 19500): Transaction
    {
        return DB::transaction(function () use ($ref, $debit, $price) {
            $other = $this->order->refresh()->replicate(['trx_id', 'ref_id', 'evidence_count']);
            $other->forceFill(['trx_id' => $ref, 'ref_id' => $ref, 'price' => $price, 'cost' => 18800, 'status' => 'success',
                'finalized_at' => now(), 'evidence_count' => 0, 'buyer_hash' => hash('sha256', 'buyer-a'), 'send_token' => null,
                'supplier_product_id' => DB::table('supplier_products')->where('buyer_sku_code', 'DEMO-ML86')->value('id')])->save();
            if ($debit !== null) {
                $this->debit($other->id, $debit);
            }
            $request = ['ref_id' => $ref, 'customer_no' => $other->destination.$other->zone, 'buyer_sku_code' => 'DEMO-ML86', 'max_price' => 19000];
            $reply = $this->success($request);
            $attempt = $other->attempts()->create([
                'supplier_product_id' => $other->supplier_product_id, 'supplier_ref_id' => $ref,
                'request' => $request, 'raw_response' => $reply, 'send_state' => 'started', 'result' => 'success', 'trust' => SupplierEvidence::VERIFIED,
            ]);
            SupplierEvidence::record($other, $attempt, 'send', $reply, 'success');

            return $other;
        });
    }

    private function assertState(string $expected): array
    {
        $summary = $this->totals();
        $this->assertSame([$expected => 1], array_filter($summary['counts']), 'Klasifikasi tidak sesuai.');

        return $summary;
    }

    public function test_late_callback_without_price_keeps_verified_cost(): void
    {
        $attempt = $this->succeedWith('SN123');
        $this->processor->callback([...$attempt->raw_response, 'price' => null]);
        $this->processor->callback(array_diff_key($attempt->raw_response, ['price' => 1]));
        $s = $this->assertState('verified');
        $this->assertSame([18800, 700, 0], [$s['verifiedCost'], $s['verifiedProfit'], $s['exposure']]);
        $this->processor->callback([...$attempt->raw_response, 'price' => 18000]);
        $this->assertSame(0, $this->assertState('disputed')['verifiedProfit']);
    }

    public function test_late_callback_with_unreadable_price_is_not_treated_as_a_duplicate(): void
    {
        $attempt = $this->succeedWith('SN123');
        $this->processor->callback([...$attempt->raw_response, 'price' => '18.800']);
        $this->assertState('unknown');
    }

    public function test_priceless_callback_never_creates_price_proof(): void
    {
        $this->supplier(fn ($r) => $this->success($r, ['price' => null, 'sn' => 'SN123']));
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->processor->callback($attempt->raw_response);
        $this->assertSame(0, $this->assertState('estimated')['verifiedCost']);
        // Tanpa penanda estimasi pun, bukti tanpa harga tidak membuktikan biaya.
        $copy = $this->signed('NOPRICE');
        $this->assertSame(1, $this->totals()['counts']['verified']);
        $copy->attempts()->sole()->update(['raw_response' => [...$copy->attempts()->sole()->raw_response, 'price' => null]]);
        $this->assertSame(1, $this->totals()['counts']['unknown']);
    }

    public function test_late_callback_keeps_transcription_unless_it_conflicts(): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, 'Sukses');
        $this->processor->callback($this->success($attempt->request, ['price' => null]));
        $s = $this->assertState('transcription');
        $this->assertSame([19500, 19500 - $this->order->refresh()->cost, 0], [$s['estimatedRevenue'], $s['provisionalProfit'], $s['verifiedCost']]);
        $this->processor->callback($this->failure($attempt->request));
        $this->assertSame(0, $this->assertState('disputed')['provisionalProfit']);
    }

    public function test_late_callback_with_other_price_disputes_transcription(): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, 'Sukses');
        $this->processor->callback($this->success($attempt->request, ['price' => 18000]));
        $this->assertState('disputed');
    }

    public function test_broken_chain_stays_closed(): void
    {
        $attempt = $this->succeedWith('SN123');
        $this->processor->callback([...$attempt->raw_response, 'price' => null]);
        // Baris susulan palsu: hitungan dan jangkar maju, tetapi tanda tangannya tidak sah.
        $hash = str_repeat('a', 64);
        DB::table('supplier_evidence')->insert([
            'transaction_id' => $this->order->id, 'transaction_attempt_id' => $attempt->id, 'sequence' => 3, 'source' => 'callback',
            'trust' => SupplierEvidence::VERIFIED, 'payload_hash' => $hash, 'chain_hash' => $hash, 'payload' => 'x',
            'classification' => 'success', 'received_at' => now(),
        ]);
        $this->order->increment('evidence_count');
        DB::table('supplier_evidence_anchors')->where('transaction_id', $this->order->id)
            ->update(['evidence_count' => 3, 'last_evidence_hash' => $hash, 'mac' => $hash]);
        $this->assertSame(0, $this->assertState('unknown')['verifiedCost']);
    }

    public function test_legacy_attempt_without_send_state_is_transcription_only_with_executed_dual_control(): void
    {
        $attempt = $this->ambiguous();
        $attempt->update(['send_state' => null, 'raw_response' => null]);
        $this->settleWithTranscription($attempt->refresh(), 'Sukses');
        $this->assertNull($attempt->refresh()->send_state);
        $s = $this->assertState('transcription');
        $this->assertSame([19500, 0], [$s['estimatedRevenue'], $s['verifiedCost']]);
        $approval = $attempt->approval_id;
        $attempt->update(['approval_id' => null]);
        $this->assertState('unknown');
        $attempt->update(['approval_id' => $approval, 'trust' => null]);
        $this->assertState('unknown');
    }

    public function test_missing_send_state_never_yields_verified(): void
    {
        $this->succeedWith('SN123')->update(['send_state' => null]);
        $this->assertState('unknown');
    }

    public function test_success_without_finalized_at_is_reported_as_anomaly_outside_every_period(): void
    {
        $this->assertSame(0, $this->totals()['unfinalizedSuccessCount']);
        $this->succeedWith('SN123');
        $this->assertSame(0, $this->totals()['unfinalizedSuccessCount']);
        $this->order->update(['finalized_at' => null]);
        foreach (array_diff(array_keys(FinancialReport::PRESETS), ['custom']) as $period) {
            $s = (new FinancialReport(compact('period')))->summary();
            $this->assertSame([0, 1], [$s['revenue'], $s['unfinalizedSuccessCount']]);
        }
        $this->assertSame($this->order->trx_id, $this->totals()['unfinalizedSuccess'][0]->trx_id);
        $before = $this->order->refresh()->getAttributes();
        $audits = DB::table('audit_logs')->count();
        $this->actingAs($this->admin())->get('/admin')->assertOk()
            ->assertSeeText('1 transaksi sukses tidak memiliki waktu selesai.')->assertSee(route('admin.transactions.show', $this->order->id));
        $this->assertSame($before, $this->order->refresh()->getAttributes());
        $this->assertSame($audits, DB::table('audit_logs')->where('subject_type', 'transaction')->count() + DB::table('audit_logs')->where('subject_type', '!=', 'transaction')->count());
        $this->order->update(['mode' => 'sandbox']);
        $this->assertSame(0, $this->totals()['unfinalizedSuccessCount']);
        $this->order->update(['mode' => 'production', 'environment' => 'mock']);
        $this->assertSame(0, $this->totals()['unfinalizedSuccessCount']);
    }

    public function test_refund_on_success_is_disputed_for_verified_and_estimated_orders(): void
    {
        $this->supplier(fn ($r) => $this->success($r, ['price' => null]));
        $this->processor->process($this->order->id);
        $this->assertState('estimated');
        $refund = fn (int $id) => DB::table('balance_mutations')->insert([
            'user_id' => $this->member->id, 'type' => 'refund', 'amount' => 19500, 'balance_after' => 0,
            'reference_type' => 'transaction', 'reference_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $refund($this->order->id);
        $this->assertSame(0, $this->assertState('disputed')['provisionalProfit']);
        $this->order->update(['status' => 'failed']);
        $other = $this->signed('REFUNDED');
        $this->assertState('verified');
        $refund($other->id);
        $this->assertSame(0, $this->assertState('disputed')['verifiedRevenue']);
    }

    public function test_missing_debit_is_unknown_and_contradicting_debit_is_disputed(): void
    {
        $this->order->update(['status' => 'failed']);
        $this->signed('NODEBIT', null);
        $this->assertSame(0, $this->assertState('unknown')['verifiedRevenue']);
        DB::table('transactions')->where('trx_id', 'NODEBIT')->update(['status' => 'failed']);
        $this->signed('WRONGDEBIT', 19000);
        $this->assertSame(0, $this->assertState('disputed')['verifiedRevenue']);
    }

    public function test_zero_price_missing_buyer_and_wrong_product_mapping_are_not_verified(): void
    {
        $this->order->update(['status' => 'failed']);
        $order = $this->signed('IDENTITY');
        $this->assertState('verified');

        $order->update(['buyer_hash' => null]);
        $this->assertState('unknown');
        $order->update(['buyer_hash' => hash('sha256', 'buyer-a')]);

        $seller = DB::table('supplier_products')->where('id', $order->supplier_product_id)->first();
        $other = DB::table('products')->where('id', '!=', $order->product_id)->value('id');
        foreach ([['product_id' => $other], ['buyer_sku_code' => 'OTHER'], ['supplier' => 'sandbox']] as $change) {
            DB::table('supplier_products')->where('id', $seller->id)->update($change);
            $this->assertState('unknown');
            DB::table('supplier_products')->where('id', $seller->id)->update((array) $seller);
        }
        $this->assertState('verified');

        $order->update(['status' => 'failed']);
        $this->signed('FREE', 0, 0);
        $this->assertSame(0, $this->assertState('unknown')['verifiedCost']);
    }

    public function test_orphan_evidence_is_disputed_only_when_it_shows_a_conflict(): void
    {
        $this->order->update(['status' => 'success', 'finalized_at' => now()]);
        $this->assertState('unknown');
        $orphan = fn (string $class, int $sequence) => DB::table('supplier_evidence')->insert([
            'transaction_id' => $this->order->id, 'sequence' => $sequence, 'source' => 'callback', 'trust' => SupplierEvidence::VERIFIED,
            'payload_hash' => str_repeat('0', 64), 'chain_hash' => str_repeat((string) $sequence, 64), 'payload' => 'x',
            'classification' => $class, 'received_at' => now(),
        ]);
        $orphan('success', 1);
        $this->assertState('unknown');
        $orphan('conflict', 2);
        $this->assertSame(0, (int) $this->order->refresh()->evidence_count);
        $this->assertState('disputed');
    }

    public function test_ledger_and_seller_checks_do_not_add_queries_per_order(): void
    {
        $this->order->update(['status' => 'failed']);
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $summary = $this->totals();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$summary['counts']['verified'], $queries];
        };
        $this->signed('BATCH-1');
        [$one, $first] = $count();
        foreach (range(2, 8) as $i) {
            $this->signed('BATCH-'.$i);
        }
        [$eight, $second] = $count();
        $this->assertSame([1, 8, $first], [$one, $eight, $second]);
        $this->assertSame([8 * 19500, 8 * 18800, 8 * 700], [$this->totals()['revenue'], $this->totals()['verifiedCost'], $this->totals()['verifiedProfit']]);
    }

    public function test_excess_grant_must_be_executed_before_expiry(): void
    {
        $attempt = $this->ambiguous();
        $this->processor->callback($this->success($attempt->request, ['price' => 21000]));
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, ['note' => 'Pemeriksaan tagihan']);
        $this->approve($this->admin(), $id);
        $row = (array) $this->approval($id);
        $this->assertSame($id, ApprovalGrant::reconciledCosts([$this->order->id])[$this->order->id]['approval_id']);

        // Salinan bertanda tangan sah untuk target lain, dengan eksekusi sesudah tenggat.
        foreach ([900001 => 0, 900002 => 1] as $target => $late) {
            $copy = array_diff_key($row, ['id' => 1]);
            $copy['target_id'] = $target;
            $copy['request_id'] = (string) Str::uuid();
            $copy['decision_request_id'] = (string) Str::uuid();
            $copy['executed_at'] = Carbon::parse($copy['expires_at'])->addSeconds($late)->format('Y-m-d H:i:s');
            $copy['request_mac'] = IntegrityKey::mac('approval.request', ApprovalGrant::requestFields((object) $copy));
            $copy['decision_mac'] = IntegrityKey::mac('approval.decision', ApprovalGrant::decisionFields((object) $copy));
            $new = DB::table('approval_requests')->insertGetId($copy);
            DB::table('audit_logs')->insert([
                'actor_id' => $copy['maker_id'], 'action' => 'approval.proposed', 'subject_type' => 'approval', 'subject_id' => $new,
                'request_id' => $copy['request_id'], 'created_at' => now(), 'after' => json_encode([
                    'type' => $copy['action_type'], 'target' => [$copy['target_type'], $target],
                    'payload_hash' => $copy['payload_hash'], 'evidence_hash' => $copy['evidence_hash'],
                ], JSON_THROW_ON_ERROR),
            ]);
        }
        $grants = ApprovalGrant::reconciledCosts([900001, 900002]);
        $this->assertSame(21000, $grants[900001]['actual_cost']);
        $this->assertNull($grants[900002]);
    }

    public function test_excess_grant_binding_and_reconciliation_audit_are_required(): void
    {
        $attempt = $this->ambiguous();
        $this->processor->callback($this->success($attempt->request, ['price' => 21000]));
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, ['note' => 'Pemeriksaan tagihan']);
        $this->approve($this->admin(), $id);
        $this->assertState('verified');
        $buyer = $this->order->refresh()->buyer_hash;
        $this->order->update(['buyer_hash' => hash('sha256', 'buyer-b')]);
        $this->assertState('disputed');
        $this->order->update(['buyer_hash' => $buyer]);
        $this->assertState('verified');
        if (DB::getDriverName() !== 'sqlite') {
            return; // DDL di MySQL akan mengomit transaksi tes.
        }
        DB::unprepared('DROP TRIGGER audit_logs_guard_delete');
        DB::table('audit_logs')->where('action', 'transaction.excess_cost_reconciled')->delete();
        $this->assertState('disputed');
    }

    /** Kebijakan yang belum diputuskan: laporan tetap gagal tertutup atas bukti ditolak pada upaya mana pun. */
    public function test_rejected_evidence_on_any_attempt_stays_disputed(): void
    {
        $this->order->update(['status' => 'failed']);
        $order = $this->signed('MISMATCH');
        DB::transaction(fn () => SupplierEvidence::record($order, null, 'callback', ['ref_id' => 'OLD'], 'buyer_mismatch'));
        $this->assertState('disputed');
    }

    public function test_every_review_log_counts_toward_held_pending(): void
    {
        foreach (['manual', 'above_max_cost'] as $reason) {
            DB::table('audit_logs')->insert([
                'subject_type' => 'transaction', 'subject_id' => $this->order->id, 'action' => 'transaction.review_required',
                'after' => json_encode(compact('reason'), JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }
        $this->assertSame(1, $this->totals()['counts']['held']);
        $this->assertCount(1, (new FinancialReport(['period' => 'week']))->queue());
    }

    /** Tinjauan sukses dibaca berurutan: yang pertama menentukan. Cara baca jurnal tidak boleh membaliknya. */
    public function test_first_success_review_log_decides_between_unknown_and_disputed(): void
    {
        $this->order->update(['status' => 'failed']);
        $broken = ['attempt' => 1];
        $excess = ['attempt' => 1, 'issues' => ['price' => 'above_max_cost']];
        foreach (['BROKEN-FIRST' => [$broken, $excess], 'EXCESS-FIRST' => [$excess, $broken]] as $ref => $logs) {
            $order = $this->signed($ref);
            foreach ($logs as $after) {
                DB::table('audit_logs')->insert(['subject_type' => 'transaction', 'subject_id' => $order->id,
                    'action' => 'transaction.success_review', 'after' => json_encode($after), 'created_at' => now()]);
            }
        }

        $counts = $this->totals()['counts'];

        $this->assertSame(['unknown' => 1, 'disputed' => 1], array_filter($counts));
    }

    public function test_queue_skips_a_row_that_disappears_between_queries(): void
    {
        $this->order->update(['status' => 'success', 'finalized_at' => now()->subMinute()]);
        $copy = $this->order->replicate(['trx_id', 'ref_id']);
        $copy->forceFill(['trx_id' => 'GONE', 'ref_id' => 'GONE', 'finalized_at' => now()])->save();
        $deleted = false;
        DB::listen(function ($query) use (&$deleted, $copy) {
            if (! $deleted && str_contains($query->sql, 'union all')) {
                $deleted = true;
                DB::table('transactions')->where('id', $copy->id)->delete();
            }
        });
        $queue = (new FinancialReport(['period' => 'week']))->queue();
        $this->assertTrue($deleted);
        $this->assertSame([$this->order->trx_id], collect($queue->items())->pluck('trx_id')->all());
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
            $this->debit($other->id, 19500);
            $request = ['ref_id' => 'SIGN-1', 'customer_no' => $other->destination.$other->zone, 'buyer_sku_code' => 'DEMO-ML86', 'max_price' => 19000];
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
            $this->debit($id, 10000);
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
