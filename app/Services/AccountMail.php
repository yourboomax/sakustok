<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class AccountMail
{
    public function registered(User $user): bool
    {
        return $this->attempt('registration', fn () => event(new Registered($user)));
    }

    public function resend(User $user): bool
    {
        return $this->attempt('verification', fn () => $user->sendEmailVerificationNotification());
    }

    public function requestReset(string $email): void
    {
        // Broker tetap membatasi permintaan dan menyimpan token. Timeout tidak memastikan email gagal.
        $this->attempt('reset', fn () => Password::sendResetLink(['role' => 'member', 'email' => strtolower($email)]));
    }

    private function attempt(string $purpose, callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (TransportExceptionInterface) {
            // Respons transport dapat memuat alamat, tautan bertanda tangan dan detail SMTP.
            Log::warning('Pengiriman email akun belum dapat dipastikan.', ['purpose' => $purpose]);

            return false;
        }
    }
}
