<?php

use App\Services\IntegrityKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bukti pemasok bertanda HMAC dengan jangkar, artefak bukti alternatif, persetujuan yang tidak
 * dapat diubah, snapshot webhook per event dan langkah TOTP terakhir.
 *
 * Trigger append-only memerlukan hak TRIGGER. MySQL dengan binary log juga memerlukan
 * log_bin_trust_function_creators=1 atau hak SUPER saat migrasi. Hak ini diuji lebih dulu,
 * sebelum satu pun tabel berubah.
 */
return new class extends Migration
{
    private const TRIGGERS = [
        'supplier_evidence_no_update' => 'supplier_evidence',
        'supplier_evidence_no_delete' => 'supplier_evidence',
        'evidence_anchors_step' => 'supplier_evidence_anchors',
        'evidence_anchors_no_delete' => 'supplier_evidence_anchors',
        'evidence_artifacts_no_update' => 'evidence_artifacts',
        'evidence_artifacts_no_delete' => 'evidence_artifacts',
        'approval_requests_immutable' => 'approval_requests',
        'approval_requests_no_delete' => 'approval_requests',
    ];

    public function up(): void
    {
        foreach (['supplier_evidence', 'approval_requests'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("Migrasi dihentikan sebelum mengubah skema: {$table} sudah berisi data format lama yang belum memakai HMAC. Data tidak diubah. Pindahkan data lewat prosedur yang ditinjau, jangan dihapus.");
            }
        }
        $this->probeTriggers();

        // Kosong (diperiksa di atas). Dibuat ulang karena payload, hash dan kunci uniknya berubah arti.
        Schema::drop('supplier_evidence');
        Schema::create('supplier_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions');
            $table->foreignId('transaction_attempt_id')->nullable()->constrained('transaction_attempts');
            // Urutan per transaksi. Unik, sehingga dua baris tidak bisa bercabang dari induk yang sama.
            $table->unsignedInteger('sequence');
            // send, check, callback, stale_send, stale_check, dual_control
            $table->string('source', 24);
            // verified_provider atau operator_transcription
            $table->string('trust', 24);
            $table->string('provider_ref', 100)->nullable();
            // Terenkripsi dengan APP_KEY. Callback: byte badan yang ditandatangani pemasok.
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->string('signature', 80)->nullable();
            $table->string('classification', 24);
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->unsignedBigInteger('approval_id')->nullable();
            $table->char('previous_hash', 64)->nullable();
            $table->char('chain_hash', 64);
            // String waktu UTC aplikasi, bukan TIMESTAMP, agar HMAC tidak bergantung zona waktu sesi.
            $table->string('received_at', 19);
            $table->unique(['transaction_id', 'sequence']);
        });
        Schema::create('supplier_evidence_anchors', function (Blueprint $table) {
            $table->unsignedBigInteger('transaction_id')->primary();
            $table->foreign('transaction_id')->references('id')->on('transactions');
            $table->unsignedInteger('evidence_count');
            $table->char('last_evidence_hash', 64);
            $table->char('mac', 64);
        });
        Schema::create('evidence_artifacts', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->unique();
            $table->foreignId('transaction_id')->constrained('transactions');
            $table->foreignId('transaction_attempt_id')->constrained('transaction_attempts');
            // provider_dashboard atau support_ticket
            $table->string('kind', 24);
            $table->string('reference', 100);
            $table->string('observed_at', 19);
            $table->string('filename', 120);
            $table->string('mime', 60);
            $table->unsignedInteger('size');
            $table->char('sha256', 64);
            $table->longText('content');
            $table->foreignId('uploaded_by')->constrained('users');
            $table->string('uploaded_at', 19);
            $table->char('mac', 64);
        });

        Schema::table('approval_requests', function (Blueprint $table) {
            // HMAC seluruh isi pengajuan, masukan pengaju, dan keputusan.
            $table->char('input_mac', 64)->nullable();
            $table->char('request_mac', 64)->nullable();
            $table->json('decision_check')->nullable();
            $table->char('decision_mac', 64)->nullable();
            // Diisi sekali saat tindakan dijalankan. Persetujuan tidak dapat dipakai dua kali.
            $table->timestamp('executed_at')->nullable();
        });
        Schema::table('transactions', fn (Blueprint $table) => $table->timestamp('conflict_at')->nullable());
        Schema::table('transaction_attempts', function (Blueprint $table) {
            $table->string('trust', 24)->nullable();
            $table->unsignedBigInteger('approval_id')->nullable();
        });
        Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->longText('payload')->nullable());
        Schema::table('users', fn (Blueprint $table) => $table->unsignedBigInteger('two_factor_last_step')->nullable());

        DB::table('transactions')->whereIn('id', DB::table('audit_logs')->where('subject_type', 'transaction')
            ->where('action', 'transaction.conflict')->select('subject_id'))->update(['conflict_at' => now()]);
        // Upaya sampai ID ini selesai sebelum riwayat bukti ada. Upaya sesudahnya wajib punya bukti.
        $last = (string) (DB::table('transaction_attempts')->max('id') ?? 0);
        DB::table('settings')->updateOrInsert(['key' => 'evidence_baseline'],
            ['value' => $last.':'.IntegrityKey::mac('evidence.baseline', $last)]);

        $this->createTriggers();
    }

    public function down(): void
    {
        // Seluruh pemeriksaan sebelum DDL pertama. DDL MySQL tidak dapat dibatalkan.
        $held = array_keys(array_filter([
            'bukti pemasok' => DB::table('supplier_evidence')->exists() || DB::table('supplier_evidence_anchors')->exists(),
            'artefak bukti' => DB::table('evidence_artifacts')->exists(),
            'persetujuan dua admin' => DB::table('approval_requests')->exists(),
            'snapshot webhook' => DB::table('webhook_deliveries')->whereNotNull('payload')->exists(),
            'SN yang dilepas' => DB::table('transactions')->whereNotNull('sn_release_hash')->exists(),
        ]));
        if ($held) {
            throw new RuntimeException('Rollback ditolak, tidak ada yang diubah. Data berikut akan hilang: '.implode(', ', $held).'. Kembalikan kode aplikasi tanpa migrate:rollback.');
        }

        foreach (array_keys(self::TRIGGERS) as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        }
        DB::table('settings')->where('key', 'evidence_baseline')->delete();
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('two_factor_last_step'));
        Schema::table('webhook_deliveries', fn (Blueprint $table) => $table->dropColumn('payload'));
        Schema::table('transaction_attempts', fn (Blueprint $table) => $table->dropColumn(['trust', 'approval_id']));
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('conflict_at'));
        Schema::table('approval_requests', fn (Blueprint $table) => $table->dropColumn(['input_mac', 'request_mac', 'decision_check', 'decision_mac', 'executed_at']));
        Schema::drop('evidence_artifacts');
        Schema::drop('supplier_evidence_anchors');
        // supplier_evidence kosong. Migrasi 2026_12_25_000001 menghapusnya saat rollback berikutnya.
    }

    private function probeTriggers(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Migrasi dihentikan: trigger append-only bukti baru tersedia untuk MySQL, MariaDB dan SQLite.');
        }
        Schema::dropIfExists('evidence_trigger_probe');
        Schema::create('evidence_trigger_probe', fn (Blueprint $table) => $table->id());
        try {
            DB::unprepared($this->trigger('evidence_trigger_probe_no_delete', 'evidence_trigger_probe', 'DELETE', null, 'probe'));
        } catch (Throwable $error) {
            throw new RuntimeException('Migrasi dihentikan sebelum mengubah skema: akun basis data tidak dapat membuat trigger. Beri hak TRIGGER, dan untuk MySQL dengan binary log setel log_bin_trust_function_creators=1 selama migrasi.', 0, $error);
        } finally {
            Schema::dropIfExists('evidence_trigger_probe');
        }
    }

    private function createTriggers(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        // Pembanding aman NULL.
        $same = fn (string $column) => $sqlite ? "NEW.{$column} IS OLD.{$column}" : "NEW.{$column} <=> OLD.{$column}";
        $frozen = implode(' AND ', array_map($same, ['id', 'request_id', 'action_type', 'target_type', 'target_id', 'payload', 'payload_hash',
            'evidence_hash', 'reason', 'maker_id', 'expires_at', 'created_at', 'input_mac', 'request_mac']));
        $decided = implode(' AND ', array_map($same, ['status', 'approver_id', 'decision_request_id', 'decision_reason',
            'decision_check', 'decision_mac', 'approved_at', 'decided_at']));

        foreach (['supplier_evidence' => 'supplier_evidence', 'evidence_artifacts' => 'evidence_artifacts'] as $prefix => $table) {
            DB::unprepared($this->trigger("{$prefix}_no_update", $table, 'UPDATE', null, "{$table} is append-only"));
            DB::unprepared($this->trigger("{$prefix}_no_delete", $table, 'DELETE', null, "{$table} is append-only"));
        }
        DB::unprepared($this->trigger('evidence_anchors_step', 'supplier_evidence_anchors', 'UPDATE',
            'NEW.transaction_id = OLD.transaction_id AND NEW.evidence_count = OLD.evidence_count + 1', 'evidence anchor only moves forward'));
        DB::unprepared($this->trigger('evidence_anchors_no_delete', 'supplier_evidence_anchors', 'DELETE', null, 'evidence anchor cannot be deleted'));
        // Pengajuan tidak berubah. Keputusan ditulis sekali dari pending. Sesudah itu hanya executed_at
        // yang boleh diisi, satu kali, pada pengajuan yang disetujui.
        DB::unprepared($this->trigger('approval_requests_immutable', 'approval_requests', 'UPDATE',
            "({$frozen}) AND ((OLD.status = 'pending' AND OLD.executed_at IS NULL)
                OR (OLD.status = 'approved' AND OLD.executed_at IS NULL AND NEW.executed_at IS NOT NULL AND {$decided}))",
            'approval request is immutable'));
        DB::unprepared($this->trigger('approval_requests_no_delete', 'approval_requests', 'DELETE', null, 'approval request cannot be deleted'));
    }

    /** Trigger yang menolak operasi, kecuali bila $allowed terpenuhi. */
    private function trigger(string $name, string $table, string $event, ?string $allowed, string $message): string
    {
        if (DB::getDriverName() === 'sqlite') {
            $when = $allowed === null ? '' : "WHEN NOT COALESCE(({$allowed}), 0)";

            return "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW {$when}
                BEGIN SELECT RAISE(ABORT, '{$message}'); END";
        }
        $signal = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}';";

        return "CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW BEGIN "
            .($allowed === null ? $signal : "IF NOT COALESCE(({$allowed}), 0) THEN {$signal} END IF;").' END';
    }
};
