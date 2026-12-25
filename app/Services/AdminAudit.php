<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminAudit
{
    /** Satu hasil per pemanggilan. Jangan sertakan argv, OTP, token atau identitas dari lingkungan. */
    public static function cli(string $command, string $action, string $type, int $target, ?int $actorId, string $outcome, string $reason, array $details = []): void
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $metadata = [
            'command' => $command, 'correlation_id' => (string) Str::uuid(),
            'process' => ['pid' => getmypid(), 'effective_uid' => $uid, 'source' => $uid === null ? 'unavailable' : 'posix'],
            'outcome' => $outcome, 'reason' => $reason,
        ];
        DB::table('audit_logs')->insert([
            'actor_id' => $outcome === 'success' ? $actorId : null, 'action' => $action,
            'subject_type' => $type, 'subject_id' => $target,
            'after' => json_encode($metadata + $details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    /**
     * Audit admin ditulis di transaksi yang sama dengan mutasinya. Kewenangan pelaksana dibaca ulang
     * dari basis data (kunci bersama) di sini, sehingga admin yang dibekukan atau diturunkan saat
     * sesi lamanya masih aktif tidak bisa menyelesaikan mutasi: transaksi dibatalkan seluruhnya.
     */
    public static function record(User $actor, string $action, string $type, int $id, array $before, array $after, ?string $requestId = null): void
    {
        self::authorize($actor);
        DB::table('audit_logs')->insert([
            'actor_id' => $actor->id, 'action' => $action, 'subject_type' => $type, 'subject_id' => $id, 'request_id' => $requestId,
            'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($after, JSON_THROW_ON_ERROR),
            'ip' => request()->ip(), 'created_at' => now(),
        ]);
    }

    /**
     * Panggil sebagai langkah pertama transaksi admin. Akun pelaksana dikunci sebelum baris lain,
     * sama dengan urutan ApprovalService, sehingga mutasi admin tidak saling mengunci terbalik.
     */
    public static function authorize(User $actor, bool $exclusive = false): void
    {
        abort_unless($actor->isAdmin(), 403);
        abort_unless(ActiveAccount::lock($actor->id, $exclusive)->isAdmin(), 403);
    }

    /**
     * Catatan tanpa pemeriksaan kewenangan, untuk proses CLI dan untuk kegagalan operasi yang sudah
     * dimulai admin: admin yang dibekukan di tengah proses tidak boleh menghilangkan jejaknya.
     */
    public static function note(?User $actor, string $action, string $type, int $id, array $after): void
    {
        DB::table('audit_logs')->insert([
            'actor_id' => $actor?->id, 'action' => $action, 'subject_type' => $type, 'subject_id' => $id,
            'after' => json_encode($after, JSON_THROW_ON_ERROR), 'ip' => $actor ? request()->ip() : null, 'created_at' => now(),
        ]);
    }
}
