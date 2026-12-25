<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Riwayat bukti pemasok append-only. Respons baru tidak pernah menimpa respons lama.
        // chain_hash mengikat setiap baris ke baris sebelumnya pada transaksi yang sama, sehingga
        // perubahan atau penghapusan di luar aplikasi dapat dideteksi saat audit.
        Schema::create('supplier_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('transactions');
            $table->foreignId('transaction_attempt_id')->nullable()->constrained('transaction_attempts');
            // send, check, callback, stale_send, stale_check, dual_control
            $table->string('source', 24);
            $table->string('provider_ref', 100)->nullable();
            // Callback: byte badan permintaan yang ditandatangani. Respons HTTP: JSON data pemasok.
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->string('signature', 80)->nullable();
            // success, failed, pending, acknowledged, conflict, buyer_mismatch, expired, ignored
            $table->string('classification', 24);
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->char('previous_hash', 64)->nullable();
            $table->char('chain_hash', 64);
            $table->timestamp('received_at');
            $table->index(['transaction_id', 'id']);
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->unique();
            // transaction.evidence, transaction.release_sn, transaction.refund, transaction.resolve, balance.adjust
            $table->string('action_type', 40);
            $table->string('target_type', 40);
            $table->unsignedBigInteger('target_id');
            $table->json('payload');
            $table->char('payload_hash', 64);
            $table->char('evidence_hash', 64)->nullable();
            $table->string('reason', 200);
            $table->string('status', 16)->default('pending');
            $table->foreignId('maker_id')->constrained('users');
            $table->foreignId('approver_id')->nullable()->constrained('users');
            $table->uuid('decision_request_id')->nullable()->unique();
            $table->string('decision_reason', 200)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'action_type']);
            $table->index(['target_type', 'target_id', 'status']);
        });

        // Pemeriksa wajib berbeda dari pengaju, ditegakkan juga oleh basis data.
        if (DB::getDriverName() === 'sqlite') {
            // SQLite tidak mendukung ADD CONSTRAINT pada tabel yang sudah dibuat.
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::unprepared("CREATE TRIGGER approval_requests_distinct_{$event} BEFORE {$event} ON approval_requests
                    FOR EACH ROW WHEN NEW.approver_id IS NOT NULL AND NEW.approver_id = NEW.maker_id
                    BEGIN SELECT RAISE(ABORT, 'approver_id must differ from maker_id'); END");
            }
        } else {
            DB::statement('ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_distinct
                CHECK (approver_id IS NULL OR approver_id <> maker_id)');
        }

        // Satu transaksi dapat memiliki lebih dari satu event webhook (event final, lalu event
        // pembaruan seperti pelepasan SN). Nomor percobaan unik per event, bukan per transaksi.
        // Indeks baru dibuat lebih dulu agar foreign key transaction_id tetap punya indeks.
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->unique(['transaction_id', 'event_id', 'attempt'], 'webhook_deliveries_event_attempt_unique');
        });
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropUnique(['transaction_id', 'attempt']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            // Hash SN asli pemasok yang dilepas lewat persetujuan dua admin. SN yang hash-nya cocok
            // boleh tampil walaupun pemeriksa SN menahannya (misalnya phone_like).
            $table->char('sn_release_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        // Seluruh pemeriksaan sebelum DDL pertama. DDL MySQL tidak dapat dibatalkan.
        $held = array_keys(array_filter([
            'bukti pemasok' => DB::table('supplier_evidence')->exists(),
            'persetujuan dua admin' => DB::table('approval_requests')->exists(),
            'SN yang dilepas' => DB::table('transactions')->whereNotNull('sn_release_hash')->exists(),
            // Kunci unik lama (transaksi, percobaan) tidak dapat menampung dua event.
            'webhook multi-event' => DB::table('webhook_deliveries')->select('transaction_id', 'attempt')
                ->groupBy('transaction_id', 'attempt')->havingRaw('count(*) > 1')->exists(),
        ]));
        if ($held) {
            throw new RuntimeException('Rollback ditolak, tidak ada yang diubah. Data berikut akan hilang: '.implode(', ', $held).'. Kembalikan kode aplikasi tanpa migrate:rollback.');
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('sn_release_hash');
        });
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->unique(['transaction_id', 'attempt']);
        });
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropUnique('webhook_deliveries_event_attempt_unique');
        });
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('supplier_evidence');
    }
};
