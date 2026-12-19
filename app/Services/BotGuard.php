<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class BotGuard
{
    public const HONEYPOT = 'website_url';

    public const TOKEN = '_form_started';

    public function token(string $form): string
    {
        return Crypt::encryptString(json_encode(['f' => $form, 't' => now()->timestamp], JSON_THROW_ON_ERROR));
    }

    public function check(Request $request, string $form): void
    {
        if (! config('security.bot_guard')) {
            return;
        }
        $reason = $this->reason($request, $form);
        if ($reason === null) {
            return;
        }
        DB::table('security_events')->insert([
            'event' => 'bot.blocked', 'user_id' => $request->user()?->id, 'ip' => $request->ip(),
            'http_status' => 422, 'created_at' => now(),
        ]);

        throw ValidationException::withMessages(['bot' => $reason]);
    }

    private function reason(Request $request, string $form): ?string
    {
        if (filled($request->input(self::HONEYPOT))) {
            return 'Permintaan terdeteksi otomatis. Muat ulang halaman lalu coba lagi.';
        }
        try {
            $data = json_decode(Crypt::decryptString((string) $request->input(self::TOKEN)), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.';
        }
        $age = now()->timestamp - (int) ($data['t'] ?? 0);
        if (($data['f'] ?? null) !== $form || $age > 7200) {
            return 'Formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.';
        }
        if ($age < (int) config("security.min_seconds.$form", 2)) {
            return 'Formulir dikirim terlalu cepat. Tunggu sebentar lalu coba lagi.';
        }
        $secret = config('security.turnstile.secret');
        if (filled($secret) && ! $this->turnstile($secret, (string) $request->input('cf-turnstile-response'), $request->ip())) {
            return 'Verifikasi keamanan gagal. Selesaikan verifikasi lalu coba lagi.';
        }

        return null;
    }

    private function turnstile(string $secret, string $response, ?string $ip): bool
    {
        if ($response === '' || strlen($response) > 2048) {
            return false;
        }
        try {
            return Http::asForm()->connectTimeout(3)->timeout(6)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret, 'response' => $response, 'remoteip' => $ip,
                ])->json('success') === true;
        } catch (ConnectionException) {
            return false;
        }
    }
}
