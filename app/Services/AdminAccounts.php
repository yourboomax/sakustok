<?php

namespace App\Services;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\Balance;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class AdminAccounts
{
    private const ACTIVATION_SENT = 'admin.invitation.activation_sent';

    public function overview(): array
    {
        $admins = User::where('role', 'admin')->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'status', 'email_verified_at', 'two_factor_confirmed_at']);

        $setups = $this->unclaimed()->orderBy('id')->get()->map(function ($row) {
            $reserved = AdminPasswordLogin::reserved($row);
            $active = $row->expires_at > now()->toDateTimeString();

            return $active || $reserved ? (object) [
                'name' => $row->name, 'email' => $row->email, 'maker_id' => $row->maker_id,
                'expires_at' => $active ? $row->expires_at : null, 'password_login' => $reserved,
            ] : null;
        })->filter();

        return compact('admins', 'setups');
    }

    public function hasPendingSetup(): bool
    {
        return $this->open()->exists();
    }

    // Hanya kode yang sudah diterbitkan sebelum pembuatan akun langsung tersedia.
    private function unclaimed(): Builder
    {
        return DB::table('admin_invitations')->whereNull('used_at')->whereNull('revoked_at')
            ->whereNotNull('approved_at')->whereNotNull('code_hash')->whereNotNull('seal');
    }

    private function open(): Builder
    {
        return $this->unclaimed()->where('expires_at', '>', now());
    }

    // Gunakan penguncian dan urutan yang sama dengan sakustok:admin:create.
    private function lockAdmins(): Collection
    {
        DB::table('settings')->insertOrIgnore(['key' => 'admin_provision_lock', 'value' => '1']);
        DB::table('settings')->where('key', 'admin_provision_lock')->lockForUpdate()->firstOrFail();

        return User::where('role', 'admin')->orderBy('id')->lockForUpdate()->get();
    }

    private function confirmPassword(User $actor, array $input, Collection $admins): User
    {
        $current = $admins->find($actor->id);
        abort_unless($current?->isAdmin() && $current->hasTwoFactor()
            && request()->session()->get(RequireAdminTwoFactor::SESSION_KEY) === RequireAdminTwoFactor::proof($current), 403);
        if (! Hash::check($input['current_password'], $current->password)) {
            throw ValidationException::withMessages(['current_password' => 'Kata sandi Anda tidak cocok.']);
        }

        return $current;
    }

    /** Akses operasional untuk undangan yang sudah dikirim. Tidak menerbitkan kode atau akun baru. */
    public function allowPasswordLogin(int $id, int $makerId, string $email): void
    {
        abort_unless(app()->runningInConsole(), 403);
        DB::transaction(function () use ($id, $makerId, $email) {
            $admins = $this->lockAdmins();
            $row = $this->open()->lockForUpdate()->find($id);
            if (! $row || $row->maker_id !== $makerId || $row->email !== $email || ! $this->valid($row, $admins)
                || ! DB::table('audit_logs')->where(['action' => self::ACTIVATION_SENT,
                    'subject_type' => 'admin_invitation', 'subject_id' => $id])->exists()) {
                throw ValidationException::withMessages(['invitation' => 'Undangan belum dikirim atau tidak sesuai.']);
            }
            $this->requireNewEmail($row->email);
            AdminPasswordLogin::allowInvitation($row);
        }, 3);
    }

    public function create(User $actor, array $input): void
    {
        $email = strtolower(trim($input['email']));
        try {
            DB::transaction(function () use ($actor, $input, $email) {
                $admins = $this->lockAdmins();
                $maker = $this->confirmPassword($actor, $input, $admins);
                $this->requireNewEmail($email);
                $setup = $this->unclaimed()->where('email', $email)->latest('id')->lockForUpdate()->get()
                    ->first(fn ($row) => $row->expires_at > now()->toDateTimeString() || AdminPasswordLogin::reserved($row));
                if ($setup && ($setup->maker_id !== $maker->id || ! $this->valid($setup, $admins))) {
                    throw ValidationException::withMessages(['email' => 'Email ini masih menunggu pembuatan sandi. Gunakan alamat lain.']);
                }

                $this->provision($input['name'], $email, Hash::make($input['password']), $setup, $maker);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $this->requireNewEmail($email);
            throw $exception;
        }
    }

    // Bukti asli juga mengikat identitas pemeriksa jika kode lama memerlukan dua admin.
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

    private function requireNewEmail(string $email): void
    {
        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => 'Email sudah terdaftar. Gunakan alamat baru khusus admin.']);
        }
    }

    public function setFirstPassword(array $input): bool
    {
        $hash = hash('sha256', $input['code']);
        $email = strtolower(trim($input['email']));
        if (! $this->open()->where('code_hash', $hash)->where('email', $email)->exists()) {
            throw $this->invalidCode();
        }
        $password = Hash::make($input['password']);
        try {
            return DB::transaction(function () use ($hash, $email, $password) {
                $admins = $this->lockAdmins();
                $row = $this->open()->where('code_hash', $hash)->lockForUpdate()->first();
                if (! $row || ! hash_equals($row->email, $email) || ! hash_equals($row->code_hash, $hash)
                    || ! $this->valid($row, $admins) || User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
                    throw $this->invalidCode();
                }

                return $this->provision($row->name, $email, $password, $row, null);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw $this->invalidCode();
        }
    }

    /** Kedua jalur memakai kunci yang sama. Kode lama habis bersama penyimpanan sandi pertama. */
    private function provision(string $name, string $email, string $password, ?object $setup, ?User $actor): bool
    {
        if ($setup) {
            $claim = $actor && AdminPasswordLogin::reserved($setup) ? $this->unclaimed() : $this->open();
            if ($claim->where('id', $setup->id)->where('code_hash', $setup->code_hash)
                ->update(['used_at' => now(), 'seal' => null, 'code_hash' => null]) !== 1) {
                throw $this->invalidCode();
            }
        }
        $user = new User;
        $user->forceFill(['name' => $name, 'email' => $email, 'password' => $password,
            'role' => 'admin', 'status' => 'active', 'email_verified_at' => now()])->save();
        Balance::firstOrCreate(['user_id' => $user->id]);

        $passwordLogin = $setup && AdminPasswordLogin::activate($setup, $user);
        $details = [
            'source' => $actor ? 'panel' : 'first_password',
            'password_login' => $passwordLogin, 'maker_id' => $actor?->id ?? $setup->maker_id,
            'invitation_id' => $setup?->id, 'approver_id' => $setup?->approver_id,
        ];
        if ($actor) {
            AdminAudit::record($actor, 'admin.provisioned', 'user', $user->id, [], $details);
        } else {
            AdminAudit::note(null, 'admin.provisioned', 'user', $user->id, $details);
        }
        AdminNotifications::publish('team.joined', $user->id);

        return $passwordLogin;
    }

    private function invalidCode(): ValidationException
    {
        return ValidationException::withMessages(['code' => 'Kode tidak berlaku atau sudah digunakan. Hubungi admin untuk bantuan masuk.']);
    }
}
