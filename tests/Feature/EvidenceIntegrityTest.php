<?php

namespace Tests\Feature;

use App\Models\BalanceMutation;
use App\Services\ApprovalService;
use App\Services\EvidenceArtifact;
use App\Services\IntegrityKey;
use App\Services\Suppliers\AttemptEvidence;
use App\Services\Suppliers\SupplierEvidence;
use App\Services\WalletService;
use App\Services\WebhookService;
use Closure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\LiveOrderScenario;
use Tests\RaceTestCase;

/**
 * Gemini N-02, N-04, N-08 dan rollback migrasi. Tes ini mematikan trigger seperti DBA (DDL), jadi
 * memakai DatabaseMigrations, bukan transaksi pembungkus. Berjalan di SQLite dan MySQL 8.4.
 */
class EvidenceIntegrityTest extends RaceTestCase
{
    use LiveOrderScenario;

    private const TABLES = ['supplier_evidence', 'supplier_evidence_anchors'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootScenario();
    }

    /** Tiga bukti: diakui, diakui, gagal. Pesanan gagal dan dana kembali. */
    private function threeRows(): void
    {
        $replies = [['status' => 'Pending', 'rc' => '03'], ['status' => 'Pending', 'rc' => '03'], ['status' => 'Gagal', 'rc' => '02']];
        $this->supplier(function ($request) use ($replies) {
            return [...$request, ...$replies[count($this->posts) - 1]];
        });
        foreach ($replies as $ignored) {
            $this->processor->process($this->order->id);
            $this->travel(61)->seconds();
        }
        $this->processor->process($this->order->id);
        $this->assertMoney('failed', 1);
        $this->assertCount(3, SupplierEvidence::rows($this->order->id));
    }

    private function dropTrigger(string ...$names): void
    {
        foreach ($names as $name) {
            DB::unprepared("DROP TRIGGER {$name}");
        }
    }

    private function assertBlocked(Closure $change, string $message): void
    {
        try {
            $change();
        } catch (QueryException $error) {
            $this->assertStringContainsString($message, $error->getMessage());

            return;
        }
        $this->fail('Trigger harus menolak perubahan.');
    }

    public function test_binding_migration_restores_existing_anchor_and_legacy_pending_requires_review(): void
    {
        $this->supplier(fn ($request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $migration = $this->migration('2026_12_27_000001_bind_transaction_evidence');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('transactions', 'evidence_count'));
        $this->order->attempts()->create(['supplier_ref_id' => 'S-LEGACY', 'result' => 'pending', 'send_state' => 'started',
            'request' => ['ref_id' => 'S-LEGACY'], 'raw_response' => ['rc' => '03']]);
        $migration->up();
        $this->assertSame(1, (int) $this->order->refresh()->evidence_count);
        $this->assertTrue($this->order->needs_review);
        $this->assertFalse(SupplierEvidence::intact($this->order->id));
        $this->assertMoney('pending', 0);
    }

    public function test_reserved_summary_with_prior_evidence_cannot_be_sent_or_recovered_as_unsent(): void
    {
        $this->supplier(fn ($request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $attempt->update(['send_state' => 'reserved', 'raw_response' => null, 'trust' => null]);
        $this->travel(2)->minutes();
        $this->processor->process($this->order->id);
        $this->travel(16)->minutes();
        $this->processor->poll();
        $this->assertCount(1, $this->posts);
        $this->assertSame('pending', $attempt->refresh()->result);
        $this->assertTrue($this->order->refresh()->needs_review);
        $this->assertMoney('pending', 0);
    }

    public function test_missing_success_evidence_prevents_excess_cost_approval(): void
    {
        $this->supplier(fn ($request) => $this->success($request, ['price' => 21000]));
        $this->processor->process($this->order->id);
        $id = $this->propose($this->admin(), ApprovalService::EXCESS, $this->order->id, ['note' => 'Tagihan diperiksa']);
        $this->dropTrigger('supplier_evidence_no_delete');
        DB::table('supplier_evidence')->where('transaction_id', $this->order->id)->delete();
        $this->assertRefused('22', fn () => $this->approve($this->admin(), $id));
        $this->assertNull($this->approval($id)->executed_at);
        $this->assertMoney('pending', 0);
        $this->assertDatabaseCount('webhook_deliveries', 0);
    }

    public function test_financial_triggers_and_pending_evidence_checkpoint(): void
    {
        $this->supplier(fn ($request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $id = $this->propose($this->admin(), 'balance.adjust', $this->member->id, ['amount' => 100]);
        foreach (['balance_mutations', 'audit_logs'] as $table) {
            $this->assertBlocked(fn () => DB::table($table)->update(['created_at' => now()]), 'append-only');
            $this->assertBlocked(fn () => DB::table($table)->delete(), 'append-only');
        }
        foreach ([['executed_at' => now()], ['status' => 'approved'], ['decision_reason' => 'pending']] as $change) {
            $this->assertBlocked(fn () => DB::table('approval_requests')->where('id', $id)->update($change), 'immutable');
        }
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
        $this->dropTrigger('supplier_evidence_no_delete', 'evidence_anchors_no_delete');
        DB::table('supplier_evidence')->delete();
        DB::table('supplier_evidence_anchors')->delete();
        $this->assertFalse(SupplierEvidence::intact($this->order->id));
        $this->travel(2)->minutes();
        $this->processor->process($this->order->id);
        $this->assertCount(1, $this->posts);
        $this->assertMoney('pending', 0);
    }

    public function test_triggers_block_every_update_and_delete_of_evidence_artifacts_and_approvals(): void
    {
        $attempt = $this->ambiguous();
        $this->settleWithTranscription($attempt, 'Gagal');
        $evidence = fn () => DB::table('supplier_evidence');
        foreach (['payload' => 'x', 'classification' => 'success', 'received_at' => '2020-01-01 00:00:00', 'transaction_id' => $this->order->id] as $column => $value) {
            $this->assertBlocked(fn () => $evidence()->update([$column => $value]), 'append-only');
        }
        $this->assertBlocked(fn () => $evidence()->delete(), 'append-only');
        $this->assertBlocked(fn () => DB::table('supplier_evidence_anchors')->update(['evidence_count' => 0]), 'only moves forward');
        $this->assertBlocked(fn () => DB::table('supplier_evidence_anchors')->delete(), 'cannot be deleted');
        $this->assertBlocked(fn () => DB::table('evidence_artifacts')->update(['reference' => 'LAIN']), 'append-only');
        $this->assertBlocked(fn () => DB::table('evidence_artifacts')->delete(), 'append-only');
        foreach (['payload' => '{}', 'maker_id' => $this->member->id, 'status' => 'pending', 'reason' => 'Diubah', 'executed_at' => null] as $column => $value) {
            $this->assertBlocked(fn () => DB::table('approval_requests')->update([$column => $value]), 'immutable');
        }
        $this->assertBlocked(fn () => DB::table('approval_requests')->delete(), 'cannot be deleted');
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
    }

    public function test_every_tampering_without_triggers_is_detected_and_blocks_the_refund(): void
    {
        $this->threeRows();
        $this->loseRefund();
        $this->assertNull(AttemptEvidence::refundBlock($this->order->refresh()));
        $other = $this->order->replicate()->fill(['ref_id' => 'INV-2', 'trx_id' => 'TRX-LAIN']);
        $other->save();
        $this->dropTrigger('supplier_evidence_no_update', 'supplier_evidence_no_delete', 'evidence_anchors_step', 'evidence_anchors_no_delete');

        $row = fn (int $sequence) => DB::table('supplier_evidence')->where('transaction_id', $this->order->id)->where('sequence', $sequence);
        $anchor = fn () => DB::table('supplier_evidence_anchors')->where('transaction_id', $this->order->id);
        $forged = Crypt::encryptString(json_encode(['status' => 'Gagal', 'rc' => '02']));
        $tampering = [
            'baris terakhir dihapus' => fn () => $row(3)->delete(),
            'baris tengah dihapus' => fn () => $row(2)->delete(),
            'semua baris dihapus' => fn () => DB::table('supplier_evidence')->delete(),
            'semua baris dan jangkar dihapus' => function () use ($anchor) {
                DB::table('supplier_evidence')->delete();
                $anchor()->delete();
            },
            'jangkar dihapus' => fn () => $anchor()->delete(),
            'payload diganti ciphertext sah' => fn () => $row(3)->update(['payload' => $forged]),
            'payload dan hash polos diganti' => fn () => $row(3)->update(['payload' => $forged, 'payload_hash' => hash('sha256', $forged)]),
            'payload rusak' => fn () => $row(3)->update(['payload' => 'x']),
            'signature' => fn () => $row(3)->update(['signature' => 'hmac-sha1:verified']),
            'provider_ref' => fn () => $row(3)->update(['provider_ref' => 'S-LAIN']),
            'received_at' => fn () => $row(3)->update(['received_at' => '2020-01-01 00:00:00']),
            'classification' => fn () => $row(1)->update(['classification' => 'failed']),
            'trust' => fn () => $row(3)->update(['trust' => 'operator_transcription']),
            'dipindah ke transaksi lain' => fn () => $row(3)->update(['transaction_id' => $other->id]),
            'urutan ditukar' => function () use ($row) {
                $row(2)->update(['sequence' => 99]);
                $row(3)->update(['sequence' => 2]);
                $row(99)->update(['sequence' => 3]);
            },
            'jangkar dimundurkan bersama baris terakhir' => function () use ($row, $anchor) {
                $previous = $row(2)->value('chain_hash');
                $row(3)->delete();
                $anchor()->update(['evidence_count' => 2, 'last_evidence_hash' => $previous]);
            },
            'MAC jangkar' => fn () => $anchor()->update(['mac' => str_repeat('a', 64)]),
            'rantai dihitung ulang tanpa kunci' => function () use ($row, $anchor) {
                $hash = hash('sha256', 'rantai palsu');
                $row(3)->update(['classification' => 'success', 'chain_hash' => $hash]);
                $anchor()->update(['last_evidence_hash' => $hash, 'mac' => hash('sha256', $hash)]);
            },
        ];
        $saved = array_map(fn ($table) => DB::table($table)->get()->map(fn ($item) => (array) $item)->all(), array_combine(self::TABLES, self::TABLES));
        foreach ($tampering as $name => $change) {
            $change();
            $this->assertFalse(SupplierEvidence::intact($this->order->id), $name);
            $this->assertNull(SupplierEvidence::rows($this->order->id), $name);
            $this->assertSame('evidence_not_intact', AttemptEvidence::refundBlock($this->order->refresh()), $name);
            $this->assertRefused('22', fn () => $this->propose($this->admin(), 'transaction.refund', $this->order->id));
            foreach (array_reverse(self::TABLES) as $table) {
                DB::table($table)->delete();
            }
            foreach (self::TABLES as $table) {
                DB::table($table)->insert($saved[$table]);
            }
            $this->assertTrue(SupplierEvidence::intact($this->order->id), $name.' sudah dipulihkan');
        }
        $this->assertSame(0, BalanceMutation::where('type', 'refund')->count());

        // Kunci HMAC lain menolak semuanya. Rotasi lewat APP_PREVIOUS_KEYS tetap menerima.
        $key = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertFalse(IntegrityKey::verify('evidence.anchor', ['x' => 1], hash('sha256', 'x')));
        $this->assertFalse($this->anchorVerifies());
        config(['app.previous_keys' => [$key]]);
        $this->assertTrue($this->anchorVerifies());
    }

    private function anchorVerifies(): bool
    {
        $anchor = DB::table('supplier_evidence_anchors')->where('transaction_id', $this->order->id)->first();

        return IntegrityKey::verify('evidence.anchor', ['transaction_id' => $this->order->id, 'evidence_count' => (int) $anchor->evidence_count,
            'last_evidence_hash' => $anchor->last_evidence_hash], $anchor->mac);
    }

    public function test_failed_evidence_insert_rolls_back_the_anchor_the_attempt_and_the_money(): void
    {
        $attempt = $this->ambiguous();
        $fail = true;
        // Baris bukti sudah ditulis. Penulisan jangkar gagal.
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_contains($sql, 'insert into') && str_contains($sql, 'supplier_evidence_anchors')) {
                throw new RuntimeException('Jangkar gagal');
            }
        });
        try {
            $this->processor->callback($this->failure($attempt->request));
            $this->fail('Kegagalan harus diteruskan agar pemasok mengirim ulang.');
        } catch (RuntimeException $error) {
            $this->assertSame('Jangkar gagal', $error->getMessage());
        }
        $this->assertSame([0, 0], [DB::table('supplier_evidence')->count(), DB::table('supplier_evidence_anchors')->count()]);
        $this->assertSame('pending', $attempt->refresh()->result);
        $this->assertMoney('pending', 0);
        $fail = false;
        $this->processor->callback($this->failure($attempt->request));
        $this->assertMoney('failed', 1);
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
    }

    public function test_forged_approval_payload_with_a_matching_hash_never_executes(): void
    {
        [$maker, $checker] = [$this->admin(), $this->admin()];
        $id = $this->propose($maker, 'balance.adjust', $this->member->id, ['amount' => 100], 'Koreksi saldo uji');
        $this->dropTrigger('approval_requests_immutable', 'approval_requests_guard_update', 'audit_logs_guard_update');
        $row = (array) $this->approval($id);
        $payload = ['member_id' => $this->member->id, 'amount' => 900000];
        $audit = DB::table('audit_logs')->where('action', 'approval.proposed')->first();
        $forgeries = [
            'payload saja' => ['payload' => json_encode($payload)],
            'payload dan hash SHA-256' => ['payload' => json_encode($payload), 'payload_hash' => hash('sha256', json_encode($payload))],
            'pengaju diganti' => ['maker_id' => $this->admin()->id],
            'target diganti' => ['target_id' => $maker->id],
            'jenis diganti' => ['action_type' => 'transaction.resolve'],
            'batas waktu diperpanjang' => ['expires_at' => now()->addYear()->format('Y-m-d H:i:s')],
        ];
        foreach ($forgeries as $name => $change) {
            DB::table('approval_requests')->where('id', $id)->update($change);
            if (isset($change['payload_hash'])) {
                // Penyerang juga menyamakan hash di audit pengajuan.
                DB::table('audit_logs')->where('id', $audit->id)->update(['after' => json_encode([...json_decode($audit->after, true), 'payload_hash' => $change['payload_hash']])]);
            }
            $this->assertRefused('24', fn () => $this->approve($checker, $id));
            $this->assertSame('pending', $this->approval($id)->status, $name);
            DB::table('approval_requests')->where('id', $id)->update($row);
            DB::table('audit_logs')->where('id', $audit->id)->update(['after' => $audit->after]);
        }
        // Status approved yang ditulis langsung tidak dapat dipakai untuk memindahkan dana.
        DB::table('approval_requests')->where('id', $id)->update(['status' => 'approved', 'approver_id' => $checker->id]);
        $this->assertRefused('13', fn () => app(WalletService::class)->adjust($checker, $this->member, 100, 'Koreksi saldo uji', $row['request_id'], $id));
        $this->assertSame(0, BalanceMutation::where('type', 'adjustment')->count());
        DB::table('approval_requests')->where('id', $id)->update($row);
        $this->assertSame('approved', $this->approve($checker, $id));
        $this->assertSame(100, BalanceMutation::where('type', 'adjustment')->sole()->amount);
    }

    public function test_replaced_artifact_cannot_be_opened_or_approved(): void
    {
        $attempt = $this->ambiguous();
        $id = $this->proposeEvidence($this->admin(), $attempt, 'Gagal');
        $this->dropTrigger('evidence_artifacts_no_update');
        DB::table('evidence_artifacts')->update(['content' => Crypt::encryptString('artefak lain')]);
        $checker = $this->admin();
        $this->assertNull(EvidenceArtifact::open($checker, $id));
        $this->assertRefused('22', fn () => $this->approve($checker, $id, check: $this->evidenceCheck($attempt, 'Gagal')));
        $this->assertMoney('pending', 0);
    }

    public function test_unsigned_or_raised_baseline_does_not_excuse_missing_evidence(): void
    {
        $this->threeRows();
        $this->loseRefund();
        $this->dropTrigger('supplier_evidence_no_delete', 'evidence_anchors_no_delete');
        DB::table('supplier_evidence')->delete();
        DB::table('supplier_evidence_anchors')->delete();
        $signed = DB::table('settings')->where('key', 'evidence_baseline')->value('value');
        foreach (['999999', '999999:'.explode(':', $signed)[1], '', '999999:'.IntegrityKey::mac('evidence.baseline', '999999')] as $forged) {
            DB::table('settings')->where('key', 'evidence_baseline')->update(['value' => $forged]);
            $this->assertFalse(SupplierEvidence::intact($this->order->id));
            $this->assertSame('evidence_not_intact', AttemptEvidence::refundBlock($this->order->refresh()));
        }
    }

    // ---------------------------------------------------------------- migrasi

    private function migration(string $name): Migration
    {
        return require database_path("migrations/{$name}.php");
    }

    private function assertMigrationRefused(Closure $run, string $message): void
    {
        try {
            $run();
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($message, $error->getMessage());

            return;
        }
        $this->fail('Migrasi harus menolak.');
    }

    public function test_rollback_with_two_webhook_events_is_refused_and_keeps_all_data(): void
    {
        $this->succeedWith('081234567890');
        app(WebhookService::class)->scheduleUpdate($this->order, (string) Str::uuid());
        $id = $this->propose($this->admin(), 'transaction.release_sn', $this->order->id);
        $this->approve($this->admin(), $id);
        $tables = ['webhook_deliveries', 'supplier_evidence', 'supplier_evidence_anchors', 'approval_requests', 'transactions', 'settings'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->get()->all(), $tables);
        $before = $snapshot();
        $this->assertGreaterThan(1, DB::table('webhook_deliveries')->distinct()->count('event_id'));
        foreach (['2026_12_26_000001_harden_evidence_and_approvals', ...array_map(fn ($file) => basename($file, '.php'),
            glob(database_path('migrations/2026_12_2[45]_000001_*.php')))] as $name) {
            $this->assertMigrationRefused(fn () => $this->migration($name)->down(), 'Rollback ditolak');
        }
        $this->assertEquals($before, $snapshot());
        // Trigger dan kolom masih lengkap: penolakan terjadi sebelum DDL pertama.
        $this->assertBlocked(fn () => DB::table('supplier_evidence')->delete(), 'append-only');
        $this->assertTrue(Schema::hasColumns('approval_requests', ['input_mac', 'decision_mac', 'executed_at']));
    }

    public function test_empty_rollback_and_reapply_restore_the_same_schema(): void
    {
        $migration = $this->migration('2026_12_26_000001_harden_evidence_and_approvals');
        $columns = fn () => array_map(fn ($table) => Schema::getColumnListing($table), ['supplier_evidence', 'supplier_evidence_anchors',
            'evidence_artifacts', 'approval_requests', 'transactions', 'transaction_attempts', 'webhook_deliveries', 'users']);
        DB::table('webhook_deliveries')->update(['payload' => null]);
        $before = $columns();
        $guards = $this->migration('2026_12_27_000002_seal_financial_journals');
        $guards->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('evidence_artifacts'));
        $this->assertFalse(Schema::hasColumn('users', 'two_factor_last_step'));
        $migration->up();
        $guards->up();
        $this->assertEqualsCanonicalizing($before, $columns());
        $this->succeedWith(self::PLN);
        $this->assertTrue(SupplierEvidence::intact($this->order->id));
        $this->assertBlocked(fn () => DB::table('supplier_evidence')->delete(), 'append-only');
    }

    public function test_upgrade_refuses_unsigned_rows_and_marks_known_conflicts(): void
    {
        $migration = $this->migration('2026_12_26_000001_harden_evidence_and_approvals');
        DB::table('webhook_deliveries')->update(['payload' => null]);
        $guards = $this->migration('2026_12_27_000002_seal_financial_journals');
        $guards->down();
        $migration->down();
        $attempt = $this->order->attempts()->create(['supplier_ref_id' => 'S-LAMA', 'result' => 'failed', 'request' => ['ref_id' => 'S-LAMA']]);
        DB::table('audit_logs')->insert(['action' => 'transaction.conflict', 'subject_type' => 'transaction', 'subject_id' => $this->order->id, 'after' => '{}', 'created_at' => now()]);
        DB::table('approval_requests')->insert(['request_id' => (string) Str::uuid(), 'action_type' => 'balance.adjust', 'target_type' => 'user',
            'target_id' => $this->member->id, 'payload' => '{}', 'payload_hash' => str_repeat('a', 64), 'reason' => 'Data lama', 'maker_id' => $this->admin()->id,
            'status' => 'pending', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertMigrationRefused(fn () => $migration->up(), 'approval_requests sudah berisi data');
        $this->assertSame(1, DB::table('approval_requests')->count());
        $this->assertFalse(Schema::hasTable('evidence_artifacts'));

        DB::table('approval_requests')->delete();
        $migration->up();
        $guards->up();
        $this->assertNotNull($this->order->refresh()->conflict_at);
        // Metadata migrasi historis dipertahankan, tanpa mengecualikan upaya lama.
        $this->assertDatabaseHas('settings', ['key' => 'evidence_baseline']);
        $this->assertFalse(AttemptEvidence::allFailed($this->order, [$attempt]));
        $this->assertFalse(SupplierEvidence::intact($this->order->id));
        $this->order->attempts()->create(['supplier_ref_id' => 'S-BARU', 'result' => 'failed', 'request' => ['ref_id' => 'S-BARU']]);
        $this->assertFalse(SupplierEvidence::intact($this->order->id));
    }
}
