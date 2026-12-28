<?php

namespace App\Services;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Mail\AdminInvitationMail;
use App\Models\Balance;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AdminInvitations
{
    public function __construct(private readonly TwoFactorGate $gate) {}

    public function overview(): array
    {
        $admins = User::where('role', 'admin')->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'status', 'email_verified_at', 'two_factor_confirmed_at']);

        return ['admins' => $admins, 'invitations' => $this->open()->latest('id')
            ->get(['id', 'name', 'email', 'maker_id', 'approved_at', 'expires_at'])];
    }

    private function open(): Builder
    {
        return DB::table('admin_invitations')->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    // Gunakan penguncian dan urutan yang sama dengan sakustok:admin:create.
    private function lockAdmins(): Collection
    {
        DB::table('settings')->insertOrIgnore(['key' => 'admin_provision_lock', 'value' => '1']);
        DB::table('settings')->where('key', 'admin_provision_lock')->lockForUpdate()->firstOrFail();

        return User::where('role', 'admin')->orderBy('id')->lockForUpdate()->get();
    }

    private function authorize(User $actor, array $input, Collection $admins): User
    {
        $current = $admins->find($actor->id);
        abort_unless($current?->isAdmin() && $current->hasTwoFactor(), 403);
        if (! Hash::check($input['current_password'], $current->password)) {
            throw ValidationException::withMessages(['current_password' => 'Kata sandi Anda tidak cocok.']);
        }
        $this->gate->consume($current->id, $input['otp']);

        return $current;
    }

    public function request(User $actor, array $input): string
    {
        $invitation = $this->gate->transaction($actor->id, 'provision', function () use ($actor, $input) {
            $admins = $this->lockAdmins();
            $maker = $this->authorize($actor, $input, $admins);
            $email = strtolower(trim($input['email']));
            $this->requireNewEmail($email);
            if ($this->open()->where('email', $email)->exists()) {
                throw ValidationException::withMessages(['email' => 'Masih ada undangan aktif untuk email tersebut.']);
            }
            if ($admins->count() === 1 && $this->open()->exists()) {
                throw ValidationException::withMessages(['email' => 'Tunggu admin kedua bergabung atau batalkan undangan yang masih aktif.']);
            }
            $id = DB::table('admin_invitations')->insertGetId([
                'name' => $input['name'], 'email' => $email, 'maker_id' => $maker->id,
                'created_at' => now(), 'expires_at' => now()->addDay(),
            ]);
            $row = $this->open()->find($id);
            AdminAudit::record($maker, 'admin.invitation.requested', 'admin_invitation', $id, [], ['maker_id' => $maker->id]);
            if ($admins->count() === 1) {
                return $this->issue($row, $admins, $maker);
            }
            DB::table('admin_invitations')->where('id', $id)->update(['seal' => $this->seal($row, $admins)]);
            AdminNotifications::publish('team.requested', $id);

            return null;
        });

        return $invitation ? $this->deliver(...$invitation) : 'Pengajuan tersimpan. Admin lain dapat menyetujuinya di halaman ini.';
    }

    public function approve(User $actor, int $id, array $input): string
    {
        $invitation = $this->gate->transaction($actor->id, 'provision', function () use ($actor, $id, $input) {
            $admins = $this->lockAdmins();
            $checker = $this->authorize($actor, $input, $admins);
            $row = $this->open()->lockForUpdate()->find($id);
            if (! $row || $row->approved_at || $row->maker_id === $checker->id || ! $this->valid($row, $admins)) {
                throw ValidationException::withMessages(['invitation' => 'Pengajuan tidak berlaku atau memerlukan persetujuan admin lain.']);
            }
            $this->requireNewEmail($row->email);

            return $this->issue($row, $admins, $checker);
        });

        return $this->deliver(...$invitation);
    }

    private function issue(object $row, Collection $admins, User $checker): array
    {
        $code = Str::random(40);
        $update = ['approver_id' => $checker->id, 'approved_at' => now()->toDateTimeString(),
            'expires_at' => now()->addDay()->toDateTimeString(), 'code_hash' => hash('sha256', $code)];
        $update['seal'] = $this->seal((object) ($update + (array) $row), $admins);
        DB::table('admin_invitations')->where('id', $row->id)->update($update);
        AdminAudit::record($checker, 'admin.invitation.approved', 'admin_invitation', $row->id, [],
            ['maker_id' => $row->maker_id, 'approver_id' => $checker->id]);

        return [$row->id, $row->email, $code, $update['expires_at']];
    }

    // Pasang identitas, masa berlaku dan bukti kedua admin ke kode. Perubahan sandi/2FA membatalkan izin.
    private function seal(object $row, Collection $admins): string
    {
        $proof = [];
        foreach (array_filter([$row->maker_id, $row->approver_id]) as $id) {
            $actor = $admins->find($id);
            if (! $actor?->isAdmin() || ! $actor->hasTwoFactor()) {
                return '';
            }
            $proof[] = [$actor->email, RequireAdminTwoFactor::proof($actor)];
        }

        return IntegrityKey::mac('admin.invitation.v1', [$row->id, $row->name, $row->email, $row->maker_id, $row->approver_id,
            $row->approved_at, $row->expires_at, $row->code_hash, $proof]);
    }

    private function valid(object $row, Collection $admins): bool
    {
        return filled($row->seal) && hash_equals($row->seal, $this->seal($row, $admins))
            && ($row->maker_id !== $row->approver_id || $admins->count() === 1);
    }

    // Kode hanya berada di memori selama pengiriman, di luar transaksi dan tanpa antrean berisi rahasia.
    private function deliver(int $id, string $email, string $code, string $expires): string
    {
        try {
            if (in_array(config('mail.default'), ['log', 'failover'], true)) {
                throw new \RuntimeException;
            }
            Mail::to($email)->send(new AdminInvitationMail($code, Carbon::parse($expires)->timezone('Asia/Jakarta')->format('d/m/Y H:i')));
        } catch (Throwable) {
            DB::transaction(function () use ($id) {
                if ($this->open()->where('id', $id)->update(['code_hash' => null, 'seal' => null, 'revoked_at' => now()])) {
                    AdminAudit::note(null, 'admin.invitation.failed', 'admin_invitation', $id, []);
                }
            });
            throw ValidationException::withMessages(['invitation' => 'Email gagal dikirim. Undangan dibatalkan. Periksa layanan email dan buat undangan baru.']);
        }

        return 'Undangan dikirim melalui email. Kode berlaku satu kali selama 24 jam.';
    }

    public function revoke(User $actor, int $id, array $input): void
    {
        $this->gate->transaction($actor->id, 'provision', function () use ($actor, $id, $input) {
            $admin = $this->authorize($actor, $input, $this->lockAdmins());
            if (! $this->open()->where('id', $id)->update(['code_hash' => null, 'seal' => null, 'revoked_at' => now()])) {
                throw ValidationException::withMessages(['invitation' => 'Undangan ini sudah tidak aktif.']);
            }
            AdminAudit::record($admin, 'admin.invitation.revoked', 'admin_invitation', $id, [], []);
        });
    }

    private function requireNewEmail(string $email): void
    {
        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => 'Email sudah terdaftar. Gunakan alamat baru khusus admin.']);
        }
    }

    public function redeem(array $input): void
    {
        $invalid = ValidationException::withMessages(['code' => 'Undangan tidak valid atau sudah berakhir. Minta undangan baru kepada admin.']);
        $hash = hash('sha256', $input['code']);
        $email = strtolower(trim($input['email']));
        if (! $this->open()->where('code_hash', $hash)->where('email', $email)->exists()) {
            throw $invalid;
        }
        $password = Hash::make($input['password']);
        try {
            DB::transaction(function () use ($hash, $email, $password, $invalid) {
                $admins = $this->lockAdmins();
                $row = $this->open()->where('code_hash', $hash)->lockForUpdate()->first();
                if (! $row || ! $row->approved_at || ! $row->approver_id || ! hash_equals($row->email, $email)
                    || ! hash_equals($row->code_hash, $hash) || ! $this->valid($row, $admins)
                    || User::whereRaw('LOWER(email) = ?', [$email])->exists()
                    || $this->open()->where('id', $row->id)->where('code_hash', $hash)
                        ->update(['used_at' => now(), 'seal' => null, 'code_hash' => null]) !== 1) {
                    throw $invalid;
                }
                $user = new User;
                $user->forceFill(['name' => $row->name, 'email' => $row->email, 'password' => $password,
                    'role' => 'admin', 'status' => 'active', 'email_verified_at' => now()])->save();
                Balance::firstOrCreate(['user_id' => $user->id]);
                AdminAudit::note(null, 'admin.provisioned', 'user', $user->id, [
                    'invitation_id' => $row->id, 'maker_id' => $row->maker_id, 'approver_id' => $row->approver_id,
                ]);
                AdminNotifications::publish('team.joined', $user->id);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw $invalid;
        }
    }
}
