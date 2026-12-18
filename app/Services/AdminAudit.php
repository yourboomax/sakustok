<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdminAudit
{
    public static function record(User $actor, string $action, string $type, int $id, array $before, array $after, ?string $requestId = null): void
    {
        abort_unless($actor->isAdmin(), 403);
        DB::table('audit_logs')->insert([
            'actor_id' => $actor->id, 'action' => $action, 'subject_type' => $type, 'subject_id' => $id, 'request_id' => $requestId,
            'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($after, JSON_THROW_ON_ERROR),
            'ip' => request()->ip(), 'created_at' => now(),
        ]);
    }
}
