<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

final class SecurityPin
{
    public function __construct(private TwoFactorGate $twoFactor) {}

    public function set(User $member, array $input): void
    {
        $this->twoFactor->transaction($member->id, 'pin', function () use ($member, $input) {
            $user = User::lockForUpdate()->findOrFail($member->id);
            MemberNetwork::ensureActive($user);
            if (! Hash::check($input['current_password'], $user->password)) {
                throw new H2hException('13', 'Kata sandi tidak cocok.', 403);
            }
            if ($user->security_pin_hash) {
                $this->check($user, $input['current_pin'] ?? '');
            }
            if (! preg_match('/\A[0-9]{6}\z/', $input['pin']) || preg_match('/^([0-9])\1{5}$|^123456$|^654321$/', $input['pin'])) {
                throw new H2hException('23', 'Pilih enam angka yang tidak mudah ditebak.');
            }
            if ($user->hasTwoFactor()) {
                $this->twoFactor->consume($user->id, $input['otp'] ?? null);
            }
            $user->forceFill(['security_pin_hash' => Hash::make($input['pin'])])->save();
            AdminAudit::note($user, 'security.pin_changed', 'user', $user->id, ['pin_set' => true]);
        });
    }

    /** Dipanggil untuk akun terkunci di dalam transaksi penerbitan atau perubahan PIN. */
    public function check(User $user, string $pin): void
    {
        if (! $user->security_pin_hash || ! preg_match('/\A[0-9]{6}\z/', $pin) || ! Hash::check($pin, $user->security_pin_hash)) {
            throw new H2hException('13', 'PIN keamanan tidak sesuai. Periksa PIN Anda.', 403);
        }
    }
}
