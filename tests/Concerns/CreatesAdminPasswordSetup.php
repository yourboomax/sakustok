<?php

namespace Tests\Concerns;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\User;
use App\Services\AdminAudit;
use App\Services\IntegrityKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CreatesAdminPasswordSetup
{
    private array $codes = [];

    /** Reproduksi format yang telah dikirim, tanpa layanan penerbitan atau email baru. */
    private function sentSetup(User $maker, string $email, ?User $checker = null): object
    {
        $approved = now()->toDateTimeString();
        $expires = now()->addDay()->toDateTimeString();
        $this->codes[$email] = Str::random(40);
        $hash = hash('sha256', $this->codes[$email]);
        $id = DB::table('admin_invitations')->insertGetId([
            'email' => $email, 'name' => 'Operator', 'maker_id' => $maker->id, 'created_at' => now(),
            'expires_at' => $expires, 'approved_at' => $approved, 'approver_id' => $checker?->id, 'code_hash' => $hash,
        ]);
        $proof = [[$maker->email, RequireAdminTwoFactor::proof($maker)]];
        if ($checker) {
            $proof[] = [$checker->email, RequireAdminTwoFactor::proof($checker)];
        }
        $seal = IntegrityKey::mac('admin.invitation.v1', [$id, 'Operator', $email, $maker->id,
            $checker?->id, $approved, $expires, $hash, $proof]);
        DB::table('admin_invitations')->where('id', $id)->update(['seal' => $seal]);
        AdminAudit::note(null, 'admin.invitation.activation_sent', 'admin_invitation', $id, []);

        return DB::table('admin_invitations')->find($id);
    }
}
