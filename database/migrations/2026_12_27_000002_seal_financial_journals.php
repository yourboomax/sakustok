<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', fn (Blueprint $table) => $table->index(['subject_type', 'subject_id', 'action'], 'audit_subject_action'));
        foreach (['audit_logs', 'balance_mutations'] as $table) {
            foreach (['update', 'delete'] as $event) {
                $this->protect($table, $event);
            }
        }
        $this->protect('approval_requests', 'update', "OLD.status = 'pending' AND (
            NEW.executed_at IS NOT NULL OR NEW.decided_at IS NULL OR NEW.status NOT IN ('approved','rejected','expired')
            OR (NEW.status = 'expired' AND (NEW.approver_id IS NOT NULL OR NEW.decision_mac IS NOT NULL
                OR NEW.decision_request_id IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.decision_reason IS NOT NULL OR NEW.decision_check IS NOT NULL))
            OR (NEW.status IN ('approved','rejected') AND (NEW.approver_id IS NULL OR NEW.approver_id = OLD.maker_id
                OR NEW.decision_request_id IS NULL OR NEW.decision_mac IS NULL OR NEW.decision_reason IS NULL
                OR (NEW.status = 'approved' AND NEW.approved_at IS NULL)
                OR (NEW.status = 'rejected' AND NEW.approved_at IS NOT NULL))))");
    }

    private function protect(string $table, string $event, string $reject = '1'): void
    {
        $message = $table === 'approval_requests' ? 'immutable approval transition' : 'append-only journal';
        $sql = "CREATE TRIGGER {$table}_guard_{$event} BEFORE {$event} ON {$table} FOR EACH ROW ";
        DB::unprepared($sql.(DB::getDriverName() === 'sqlite'
            ? "WHEN {$reject} BEGIN SELECT RAISE(ABORT, '{$message}'); END"
            : "BEGIN IF {$reject} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END IF; END"));
    }

    public function down(): void
    {
        foreach (['audit_logs_guard_update', 'audit_logs_guard_delete', 'balance_mutations_guard_update',
            'balance_mutations_guard_delete', 'approval_requests_guard_update'] as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        }
        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropIndex('audit_subject_action'));
    }
};
