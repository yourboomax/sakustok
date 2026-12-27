<?php

namespace Tests\Feature;

use App\Models\BalanceMutation;
use App\Models\Deposit;
use App\Models\TransactionAttempt;
use App\Services\EvidenceArtifact;
use App\Services\FraudMonitor;
use App\Services\Suppliers\SupplierEvidence;
use App\Services\WalletService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\LiveOrderScenario;
use Tests\TestCase;

/**
 * Codex High 3, Gemini N-04, N-07, N-08, N-09, N-10: bukti alternatif dan persetujuan dua admin.
 * Pemalsuan baris persetujuan langsung di basis data ada di EvidenceIntegrityTest.
 */
class DualControlTest extends TestCase
{
    use LiveOrderScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootScenario();
    }

    // ---------------------------------------------------------------- bukti alternatif

    public function test_pending_serial_proposal_is_not_a_release_and_survives_rotation(): void
    {
        $sn = '081234567890';
        $this->succeedWith($sn);
        $maker = $this->admin();
        $request = (string) Str::uuid();
        $propose = fn () => $this->propose($maker, 'transaction.release_sn', $this->order->id, requestId: $request);
        $id = $propose();
        $proposal = json_decode($this->approval($id)->payload, true);
        $copy = clone $this->order;
        $copy->forceFill(['sn' => $sn, 'sn_release_hash' => $proposal['sn_hash'], 'sn_approval_id' => $id]);
        $this->assertNull($copy->memberSn());
        $this->assertRefused('13', fn () => DB::transaction(fn () => $this->processor->releaseSerial($this->order, $id, $maker->id)));
        $key = config('app.key');
        config(['app.previous_keys' => [$key], 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertSame($id, $propose());
        $this->assertRefused('24', fn () => $this->propose($maker, 'transaction.release_sn', $this->order->id, reason: 'Alasan berbeda', requestId: $request));
        $this->approve($this->admin(), $id);
        $this->assertSame($sn, $this->order->refresh()->memberSn());
        config(['app.previous_keys' => []]);
        $this->assertRefused('24', $propose);
        $this->assertNull($this->order->memberSn());
    }

    public function test_sensitive_helpers_reject_direct_calls_without_a_grant(): void
    {
        $this->ambiguous();
        $checker = $this->admin();
        $this->assertRefused('13', fn () => DB::transaction(fn () => $this->processor->applyAlternativeEvidence($this->order, $checker->id, 0)));
        $this->assertRefused('13', fn () => DB::transaction(fn () => app(FraudMonitor::class)->closeApproved($checker, 1, 0)));
        $this->assertMoney('pending', 0);
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertSame(0, $this->audits('fraud.reviewed'));
    }

    public function test_held_callbacks_after_transcription_are_only_history(): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, 'Sukses');
        $cost = $this->order->refresh()->cost;
        config(['h2h.username' => 'buyer-b']);
        $data = $this->success($attempt->request, ['price' => 999999]);
        $this->processor->callback($data);
        config(['h2h.username' => 'buyer-a']);
        $this->travel(90)->days();
        $this->processor->callback($data);
        $this->assertSame(2, $this->audits('transaction.callback_held'));
        $this->assertSame(SupplierEvidence::TRANSCRIPTION, $attempt->refresh()->trust);
        $this->assertSame([$cost, null], [$this->order->refresh()->cost, $this->order->sn]);
        $this->assertNull($this->processor->heldSerial($this->order));
        $this->assertDatabaseCount('webhook_deliveries', 1);
        $this->assertMoney('success', 0);
    }

    public function test_contradictory_serial_after_transcription_cannot_be_released(): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, 'Sukses');
        $this->processor->callback($this->success($attempt->request, ['sn' => 'SERIAL-ONE']));
        $this->processor->callback($this->success($attempt->request, ['sn' => 'SERIAL-TWO']));
        $this->assertNotNull($this->order->refresh()->conflict_at);
        $this->assertNull($this->processor->heldSerial($this->order));
        $this->assertNull($this->order->memberSn());
        $this->assertSame(SupplierEvidence::TRANSCRIPTION, $attempt->refresh()->trust);
        $this->assertDatabaseCount('webhook_deliveries', 1);
        $this->assertMoney('success', 0);
    }

    public function test_unverified_summary_cannot_authorize_a_second_seller_or_a_refund(): void
    {
        $this->supplier(fn ($request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $attempt->update(['result' => 'failed', 'raw_response' => $this->failure($attempt->request)]);
        $this->travel(2)->minutes();
        $this->processor->process($this->order->id);
        $this->assertTrue($this->order->refresh()->needs_review);
        $this->assertRefused('24', fn () => $this->failAndRefund($this->order));
        $this->assertCount(1, $this->posts);
        $this->assertMoney('pending', 0);
    }

    public function test_transcribed_failure_refunds_once_and_stays_marked_as_a_transcription(): void
    {
        $attempt = $this->ambiguous();
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $id = $this->proposeEvidence($maker, $attempt, 'Gagal');
        // Pengajuan tidak mengubah apa pun pada pesanan, dan tidak menjadi bukti pemasok.
        $this->assertMoney('pending', 0);
        $this->assertSame(0, DB::table('supplier_evidence')->count());

        $check = $this->evidenceCheck($attempt, 'Gagal');
        $this->assertRefused('13', fn () => $this->approve($maker, $id, check: $check));
        // Artefak belum dibuka oleh pemeriksa.
        $this->assertRefused('22', fn () => $this->approve($checker, $id, check: $check));
        $this->assertNotNull(EvidenceArtifact::open($checker, $id));
        // Hasil pemeriksaan mandiri berbeda atau tidak lengkap.
        foreach ([['status' => 'Sukses'], ['ref_id' => 'S-LAIN'], ['customer_no' => '1'], ['status' => '']] as $change) {
            $this->assertRefused('22', fn () => $this->approve($checker, $id, check: $this->evidenceCheck($attempt, 'Gagal', $change)));
        }
        foreach ([['method' => 'telepon'], ['reference' => 'x']] as $change) {
            $this->assertRefused('23', fn () => $this->approve($checker, $id, check: $this->evidenceCheck($attempt, 'Gagal', $change)));
        }
        $this->assertMoney('pending', 0);
        $this->assertSame('pending', $this->approval($id)->status);

        $this->assertSame('approved', $this->approve($checker, $id, check: $check));
        $this->assertMoney('failed', 1);
        $attempt->refresh();
        $this->assertSame(['failed', SupplierEvidence::TRANSCRIPTION, $id, ['error' => 'network']], [$attempt->result, $attempt->trust, (int) $attempt->approval_id, $attempt->raw_response]);
        $this->assertTrue($this->order->needs_review, 'Tinjauan tidak ditutup otomatis');
        $row = SupplierEvidence::rows($this->order->id)[0];
        $this->assertSame(['dual_control', SupplierEvidence::TRANSCRIPTION, null, $checker->id, $id],
            [$row->source, $row->trust, $row->signature, (int) $row->actor_id, (int) $row->approval_id]);
        $this->assertEquals($check, json_decode($this->approval($id)->decision_check, true));
        $this->assertEquals($check, json_decode(DB::table('audit_logs')->where('action', 'approval.approved')->value('after'), true)['check']);

        // Artefak terenkripsi, terikat hash, pengunggah, upaya, sumber dan waktu.
        $artifact = DB::table('evidence_artifacts')->sole();
        $content = $this->evidenceInput($attempt, 'Gagal')['artifact'];
        $this->assertSame([hash('sha256', $content), $maker->id, $attempt->id, 'provider_dashboard', 'TRX-DASHBOARD-1'],
            [$artifact->sha256, (int) $artifact->uploaded_by, (int) $artifact->transaction_attempt_id, $artifact->kind, $artifact->reference]);
        // Cari isi utuh. Potongan pendek seperti "PNG" dapat muncul kebetulan di ciphertext base64 yang acak.
        $this->assertStringNotContainsString($content, $artifact->content);
        $this->assertSame($content, Crypt::decryptString($artifact->content));
    }

    public function test_signed_callback_keeps_transcription_and_requires_separate_release(): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, 'Sukses');
        $this->assertMoney('success', 0);
        $this->assertSame([null, true], [$this->order->sn, $this->order->needs_review]);
        $this->assertNull($this->processor->heldSerial($this->order));
        $this->assertSame(1, DB::table('webhook_deliveries')->count());

        $this->processor->callback($this->success($attempt->request));
        $this->assertMoney('success', 0);
        $this->assertNull($this->order->sn);
        $this->assertSame(SupplierEvidence::TRANSCRIPTION, $attempt->refresh()->trust);
        $this->assertSame(1, DB::table('webhook_deliveries')->distinct()->count('event_id'));
        $this->assertNotNull($this->processor->heldSerial($this->order));
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
    }

    public function test_phone_like_serial_confirmed_after_a_transcription_still_needs_its_own_release(): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, 'Sukses');
        $this->processor->callback($this->success($attempt->request, ['sn' => '081234567890']));
        $this->assertNull($this->order->refresh()->sn);
        $this->assertNull($this->order->memberSn());
        $id = $this->propose($this->admin(), 'transaction.release_sn', $this->order->id);
        $this->assertNull($this->order->refresh()->sn);
        $this->approve($this->admin(), $id);
        $this->assertSame('081234567890', $this->order->refresh()->memberSn());
    }

    public static function contradictions(): iterable
    {
        yield 'transkripsi gagal, pemasok sukses' => ['Gagal', 'success', 1];
        yield 'transkripsi sukses, pemasok gagal' => ['Sukses', 'failure', 0];
    }

    #[DataProvider('contradictions')]
    public function test_two_admins_cannot_erase_a_conflict_with_signed_provider_evidence(string $transcribed, string $provider, int $refunds): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, $transcribed);
        $status = $this->order->refresh()->status;
        $this->processor->callback($this->{$provider}($attempt->request));
        // Uang tidak bergerak, konflik tercatat, dan dua admin pun tidak dapat menutupnya.
        $this->assertMoney($status, $refunds);
        $this->assertNotNull($this->order->conflict_at);
        $this->assertTrue($this->order->needs_review);
        foreach (['transaction.resolve', 'transaction.refund', 'transaction.release_sn'] as $type) {
            $this->assertRefused('22', fn () => $this->propose($this->admin(), $type, $this->order->id));
        }
        $this->assertMoney($status, $refunds);
    }

    public static function unverifiableEvidence(): iterable
    {
        $input = fn (array $change) => fn (TransactionAttempt $attempt) => $change;
        $statement = fn (array $change) => fn (TransactionAttempt $attempt) => ['statement' => [
            'ref_id' => $attempt->supplier_ref_id, 'customer_no' => $attempt->request['customer_no'],
            'buyer_sku_code' => $attempt->request['buyer_sku_code'], 'status' => 'Gagal', ...$change]];
        yield 'tanpa artefak' => [$input(['artifact' => null]), '23'];
        yield 'artefak teks biasa' => [$input(['artifact' => 'status: Gagal']), '23'];
        yield 'artefak terlalu besar' => [$input(['artifact' => str_repeat('x', EvidenceArtifact::MAX_BYTES + 1)]), '23'];
        yield 'sumber bukan kanal resmi' => [$input(['source' => 'whatsapp']), '23'];
        yield 'tanpa referensi' => [$input(['reference' => '']), '23'];
        yield 'waktu di masa depan' => [$input(['observed_at' => '2099-01-01 00:00:00']), '23'];
        yield 'tanpa pernyataan' => [$input(['statement' => null]), '22'];
        yield 'referensi upaya lain' => [$statement(['ref_id' => 'S-LAIN']), '22'];
        yield 'tujuan lain' => [$statement(['customer_no' => '999']), '22'];
        yield 'SKU lain' => [$statement(['buyer_sku_code' => 'LAIN']), '22'];
        yield 'status belum final' => [$statement(['status' => 'Pending']), '22'];
        yield 'rc bertentangan dengan status' => [$statement(['rc' => '00']), '22'];
        yield 'rc timeout bukan gagal final' => [$statement(['rc' => '01']), '22'];
    }

    #[DataProvider('unverifiableEvidence')]
    public function test_unverifiable_alternative_evidence_leaves_the_order_pending(Closure $change, string $reason): void
    {
        $attempt = $this->ambiguous();
        $input = $this->evidenceInput($attempt, 'Gagal', $change($attempt));
        $this->assertRefused($reason, fn () => $this->propose($this->admin(), 'transaction.evidence', $this->order->id, $input, 'Bukti tidak lengkap'));
        $this->assertMoney('pending', 0);
        $this->assertSame([0, 0, 0], [DB::table('approval_requests')->count(), DB::table('evidence_artifacts')->count(), DB::table('supplier_evidence')->count()]);
    }

    public function test_serial_and_price_typed_by_an_admin_are_dropped(): void
    {
        $attempt = $this->ambiguous();
        $input = $this->evidenceInput($attempt, 'Sukses');
        $input['statement'] += ['sn' => 'SN-KETIKAN-ADMIN', 'price' => 1];
        $id = $this->propose($this->admin(), 'transaction.evidence', $this->order->id, $input, 'Dicocokkan di dashboard');
        $this->assertStringNotContainsString('KETIKAN', $this->approval($id)->payload);
        $this->assertArrayNotHasKey('price', json_decode($this->approval($id)->payload, true)['statement']);
    }

    public function test_evidence_proposal_is_void_once_the_provider_answers(): void
    {
        $attempt = $this->ambiguous();
        $id = $this->proposeEvidence($this->admin(), $attempt, 'Gagal');
        $this->processor->callback($this->success($attempt->request));
        $checker = $this->admin();
        EvidenceArtifact::open($checker, $id);
        $this->assertRefused('22', fn () => $this->approve($checker, $id, check: $this->evidenceCheck($attempt, 'Gagal')));
        $this->assertMoney('success', 0);
    }

    public function test_evidence_flow_works_over_http_with_an_uploaded_file(): void
    {
        $attempt = $this->ambiguous();
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $input = $this->evidenceInput($attempt, 'Gagal');
        $this->actingAs($maker)->post(route('admin.approvals.store', $this->order), [
            ...$input, 'artifact' => UploadedFile::fake()->createWithContent('ekspor.png', $input['artifact']),
            'type' => 'transaction.evidence', 'reason' => 'Dicocokkan di dashboard', 'request_id' => (string) Str::uuid(),
            'password' => 'password', 'otp' => $this->otp($maker),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $id = DB::table('approval_requests')->value('id');
        $decide = ['decision' => 'approve', 'reason' => 'Diperiksa admin kedua', 'password' => 'password', 'check' => $this->evidenceCheck($attempt, 'Gagal')];
        // Halaman pemeriksa tidak membocorkan nilai yang harus diperiksanya sendiri.
        $this->actingAs($checker)->get(route('admin.approvals.index'))->assertOk()->assertDontSee($attempt->supplier_ref_id);
        $this->actingAs($checker)->get(route('admin.approvals.artifact', $id))->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($checker)->post(route('admin.approvals.decide', $id), [
            ...$decide, 'decision_request_id' => (string) Str::uuid(), 'otp' => $this->otp($checker),
        ])->assertSessionHasNoErrors()->assertSessionHas('notice', 'Pengajuan disetujui dan dijalankan.');
        $this->assertMoney('failed', 1);
        $this->assertSame(1, $this->audits('evidence.viewed'));
    }

    // ---------------------------------------------------------------- keputusan

    private function adjustment(int $amount = 700): int
    {
        return $this->propose($this->admin(), 'balance.adjust', $this->member->id, ['amount' => $amount], 'Koreksi saldo uji');
    }

    private function adjustments(): int
    {
        return BalanceMutation::where('type', 'adjustment')->count();
    }

    public function test_numeric_references_are_not_interchangeable_on_decision_replay(): void
    {
        $attempt = $this->ambiguous();
        $id = $this->proposeEvidence($this->admin(), $attempt, 'Gagal');
        $checker = $this->admin();
        $this->assertNotNull(EvidenceArtifact::open($checker, $id));
        $decision = (string) Str::uuid();
        $check = $this->evidenceCheck($attempt, 'Gagal', ['reference' => '0123']);
        $approve = fn ($data) => $this->approve($checker, $id, 'Validasi operator', $decision, $data);
        $this->assertSame('approved', $approve($check));
        $this->assertSame('approved', $approve(array_reverse($check, true)));
        foreach (['123', 123] as $other) {
            $this->assertRefused('24', fn () => $approve([...$check, 'reference' => $other]));
        }
        $this->assertSame(1, $this->audits('approval.approved'));
    }

    public function test_decision_replay_is_idempotent_only_when_identical(): void
    {
        $id = $this->adjustment();
        $checker = $this->admin();
        $decision = (string) Str::uuid();
        $this->assertSame('approved', $this->approve($checker, $id, 'Diperiksa admin kedua', $decision));
        // Identik: hasil yang sama tanpa menjalankan ulang.
        $this->assertSame('approved', $this->approve($checker, $id, 'Diperiksa admin kedua', $decision));
        // ID sama dengan alasan, keputusan, pemeriksa atau pengajuan lain ditolak.
        $this->assertRefused('24', fn () => $this->approve($checker, $id, 'Alasan yang berbeda', $decision));
        $this->assertRefused('24', fn () => $this->reject($checker, $id, 'Diperiksa admin kedua', $decision));
        $this->assertRefused('24', fn () => $this->approve($this->admin(), $id, 'Diperiksa admin kedua', $decision));
        $this->assertRefused('24', fn () => $this->approve($checker, $id, 'Diperiksa admin kedua', $decision, ['method' => 'support_ticket']));
        $other = $this->propose($this->admin(), 'balance.adjust', $this->member->id, ['amount' => 5], 'Koreksi kedua');
        $this->assertRefused('24', fn () => $this->approve($checker, $other, 'Diperiksa admin kedua', $decision));
        // ID baru pada pengajuan yang sudah diputuskan.
        $this->assertRefused('24', fn () => $this->approve($checker, $id));
        $this->assertRefused('24', fn () => $this->reject($checker, $id));
        $this->assertSame([1, 1, 'approved'], [$this->adjustments(), $this->audits('approval.approved'), $this->approval($id)->status]);
    }

    public function test_rejection_never_runs_and_cannot_be_reversed(): void
    {
        $id = $this->adjustment();
        $this->assertSame('rejected', $this->reject($this->admin(), $id));
        $this->assertRefused('24', fn () => $this->approve($this->admin(), $id));
        $this->assertSame([0, 'rejected', null], [$this->adjustments(), $this->approval($id)->status, $this->approval($id)->executed_at]);
    }

    public function test_expired_request_never_becomes_rejected_and_every_late_try_is_audited(): void
    {
        $id = $this->adjustment();
        $this->travel(25)->hours();
        $checker = $this->admin();
        $first = (string) Str::uuid();
        $this->assertRefused('24', fn () => $this->reject($checker, $id, decisionId: $first));
        $this->assertSame(['expired', null, null], [$this->approval($id)->status, $this->approval($id)->approver_id, $this->approval($id)->executed_at]);
        $this->assertRefused('24', fn () => $this->approve($checker, $id, decisionId: $first));
        $this->assertRefused('24', fn () => $this->approve($checker, $id));
        $this->assertRefused('24', fn () => $this->reject($checker, $id));
        $this->assertSame([0, 1, 2, 'expired'], [$this->adjustments(), $this->audits('approval.expired'), $this->audits('approval.late_attempt'), $this->approval($id)->status]);
        $this->assertSame([0, 0], [$this->audits('approval.rejected'), $this->audits('approval.approved')]);
    }

    public function test_proposal_replay_returns_the_same_request_and_refuses_changed_input(): void
    {
        $maker = $this->admin();
        $request = (string) Str::uuid();
        $propose = fn (int $amount, string $reason = 'Koreksi saldo uji') => $this->propose($maker, 'balance.adjust', $this->member->id, ['amount' => $amount], $reason, $request);
        $id = $propose(700);
        $this->assertSame($id, $propose(700));
        $this->assertRefused('24', fn () => $propose(701));
        $this->assertRefused('24', fn () => $propose(700, 'Alasan yang berbeda'));
        // Pengajuan kedua untuk target yang sama menunggu keputusan pertama.
        $this->assertRefused('24', fn () => $this->adjustment(5));
        $this->assertSame([1, 1], [DB::table('approval_requests')->count(), $this->audits('approval.proposed')]);
    }

    public function test_approval_needs_a_fresh_authenticator_code(): void
    {
        $id = $this->adjustment();
        $checker = $this->admin();
        foreach (['', '000000', 'abc'] as $code) {
            $this->assertRefused('13', fn () => $this->decideWithCode($checker, $id, $code));
        }
        $withoutTwoFactor = $this->admin(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
        $this->assertRefused('13', fn () => $this->decideWithCode($withoutTwoFactor, $id, '123456'));
        $this->assertSame([0, 'pending'], [$this->adjustments(), $this->approval($id)->status]);
        $this->assertSame(4, DB::table('security_events')->where('event', 'auth.two_factor_failed.decision')->count());
        // Kode yang sudah dipakai untuk satu keputusan tidak berlaku untuk keputusan berikutnya.
        $code = $this->otp($checker);
        $this->assertSame('approved', $this->decideWithCode($checker, $id, $code));
        $next = $this->adjustment(5);
        $this->assertRefused('13', fn () => $this->decideWithCode($checker, $next, $code));
        $this->assertSame('pending', $this->approval($next)->status);
    }

    public function test_failed_audit_rolls_back_money_approval_and_authenticator_use(): void
    {
        $id = $this->adjustment();
        $checker = $this->admin();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$fail) {
            if ($fail && str_contains($sql, 'audit_logs') && in_array('approval.approved', $bindings, true)) {
                throw new RuntimeException('Audit gagal');
            }
        });
        $code = $this->otp($checker);
        try {
            $this->decideWithCode($checker, $id, $code);
            $this->fail('Kegagalan audit harus diteruskan.');
        } catch (RuntimeException $error) {
            $this->assertSame('Audit gagal', $error->getMessage());
        }
        $this->assertSame([0, 'pending', null], [$this->adjustments(), $this->approval($id)->status, $this->approval($id)->executed_at]);
        $fail = false;
        // Tidak ada yang terjadi, jadi kode yang sama masih berlaku untuk percobaan ulang.
        $this->assertSame('approved', $this->decideWithCode($checker, $id, $code));
        $this->assertSame(1, $this->adjustments());
    }

    // ---------------------------------------------------------------- tinjauan deposit

    public function test_deposit_review_is_closed_only_by_a_second_admin(): void
    {
        $deposit = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'DEP-1', 'status' => 'paid']);
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $balance = app(WalletService::class)->amount($this->member->id);
        $send = fn ($admin, string $action, array $extra = []) => $this->actingAs($admin)->post(route('admin.deposits.update', $deposit), [
            'action' => $action, 'reason' => 'Cocokkan rekening koran', 'request_id' => (string) Str::uuid(), 'password' => 'password', ...$extra]);

        $send($maker, 'flag', ['password' => 'salah'])->assertSessionHasErrors('password');
        $this->assertFalse($deposit->refresh()->needs_review);
        $send($maker, 'flag')->assertSessionHasNoErrors();
        $this->assertTrue($deposit->refresh()->needs_review);
        $send($maker, 'resolve')->assertSessionHasErrors('otp');
        $send($maker, 'resolve', ['otp' => $this->otp($maker)])->assertSessionHasNoErrors();
        // Pengaju saja tidak menutup tinjauan.
        $this->assertTrue($deposit->refresh()->needs_review);
        $id = (int) DB::table('approval_requests')->where('action_type', 'deposit.resolve')->value('id');
        $this->assertRefused('13', fn () => $this->approve($maker, $id));
        $this->assertSame('approved', $this->approve($checker, $id));
        $this->assertFalse($deposit->refresh()->needs_review);
        $this->assertSame([1, 1, 1], [$this->audits('deposit.flag'), $this->audits('approval.proposed'), $this->audits('approval.approved')]);
        $this->assertSame($balance, app(WalletService::class)->amount($this->member->id));
    }

    public function test_deposit_review_follows_the_latest_payment_status(): void
    {
        $deposit = $this->makeDeposit(['user_id' => $this->member->id, 'merchant_ref' => 'DEP-1', 'needs_review' => true]);
        $this->assertRefused('22', fn () => $this->propose($this->admin(), 'deposit.resolve', $deposit->id));
        Deposit::whereKey($deposit->id)->update(['status' => 'expired']);
        $id = $this->propose($this->admin(), 'deposit.resolve', $deposit->id);
        Deposit::whereKey($deposit->id)->update(['status' => 'paid']);
        $this->assertRefused('22', fn () => $this->approve($this->admin(), $id));
        $this->assertTrue($deposit->refresh()->needs_review);
        $this->assertSame('pending', $this->approval($id)->status);
    }
}
