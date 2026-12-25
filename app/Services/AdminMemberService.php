<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminMemberService
{
    private const FIELDS = ['name', 'email', 'whatsapp', 'status'];

    public function create(User $actor, array $input): User
    {
        abort_unless($actor->isAdmin(), 403);

        try {
            return DB::transaction(function () use ($actor, $input) {
                AdminAudit::authorize($actor);
                $member = new User;
                $member->forceFill([
                    'role' => 'member',
                    'name' => $input['name'],
                    'email' => $input['email'],
                    'whatsapp' => $input['whatsapp'],
                    'status' => $input['status'],
                    'password' => Str::random(64),
                ])->save();
                AdminAudit::record($actor, 'member.created', 'user', $member->id, [], $member->only(self::FIELDS));

                return $member;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Email atau nomor WhatsApp sudah terdaftar.']);
        }
    }

    public function sendAccessLinks(User $member): bool
    {
        // Verifikasi email memerlukan login. Member menetapkan sandi sendiri melalui tautan sekali pakai.
        $reset = rescue(fn () => Password::sendResetLink(['role' => 'member', 'email' => $member->email]));
        $verification = rescue(fn () => event(new Registered($member)));

        return $reset === Password::RESET_LINK_SENT && $verification !== null;
    }

    public function update(User $actor, User $member, array $input): void
    {
        abort_unless($actor->isAdmin() && $member->role === 'member', 403);

        try {
            DB::transaction(function () use ($actor, $member, $input) {
                AdminAudit::authorize($actor);
                $member = User::where('role', 'member')->lockForUpdate()->findOrFail($member->id);
                $before = $member->only(self::FIELDS);
                $member->name = $input['name'];
                $member->whatsapp = $input['whatsapp'];
                $member->status = $input['status'];
                $after = $member->only(self::FIELDS);
                if ($member->isDirty('status')) {
                    if (blank($input['reason'] ?? null)) {
                        throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi saat mengubah status member.']);
                    }
                    $after['reason'] = $input['reason'];
                }
                $member->save();
                AdminAudit::record($actor, 'member.updated', 'user', $member->id, $before, $after);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['whatsapp' => 'Nomor WhatsApp ini sudah terdaftar.']);
        }
    }
}
