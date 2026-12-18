<?php

namespace App\Services;

use App\Models\ApiCredential;
use App\Models\User;

class CredentialService
{
    public function issue(User $user, string $mode, array $whitelist, ?string $webhookUrl): array
    {
        if ($user->isFrozen() || ! $user->hasVerifiedEmail() || ! in_array($mode, ['production', 'sandbox'], true)) {
            throw new H2hException('13', 'Akun tidak dapat mengakses API.', 403);
        }
        if ($webhookUrl !== null && (! filter_var($webhookUrl, FILTER_VALIDATE_URL)
            || ! preg_match('~\Ahttps://[a-z0-9.-]+(?:/[a-zA-Z0-9_./-]*)?\z~D', $webhookUrl)
            || ! filter_var(parse_url($webhookUrl, PHP_URL_HOST), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new H2hException('23', 'Gunakan URL HTTPS publik tanpa port, kredensial, atau query string.');
        }
        $key = 'sks_'.($mode === 'sandbox' ? 'test_' : 'prod_').bin2hex(random_bytes(24));
        $secret = bin2hex(random_bytes(32));
        ApiCredential::updateOrCreate(['user_id' => $user->id, 'mode' => $mode], [
            'api_key_hash' => hash('sha256', $key), 'api_key_prefix' => substr($key, 0, 15), 'secret' => $secret,
            'ip_whitelist' => $whitelist, 'webhook_url' => $webhookUrl, 'last_used_at' => null,
        ]);

        return compact('key', 'secret', 'mode');
    }
}
