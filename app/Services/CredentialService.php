<?php

namespace App\Services;

use App\Models\ApiCredential;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class CredentialService
{
    public function issue(User $user, string $mode, array $whitelist, ?string $webhookUrl, ?string $ip = null, ?string $version = null): array
    {
        if ($user->isFrozen() || ! $user->hasVerifiedEmail() || ! in_array($mode, ['production', 'sandbox'], true)) {
            throw new H2hException('13', 'Akun tidak dapat mengakses API.', 403);
        }
        $this->validateWebhook($webhookUrl);
        $key = 'sks_'.($mode === 'sandbox' ? 'test_' : 'prod_').bin2hex(random_bytes(24));
        $secret = bin2hex(random_bytes(32));

        DB::transaction(function () use ($user, $mode, $whitelist, $webhookUrl, $key, $secret, $ip, $version): void {
            if (ActiveAccount::lock($user->id)->role !== 'member') {
                throw new H2hException('13', 'Kredensial API hanya tersedia untuk member.', 403);
            }
            $existing = ApiCredential::where('user_id', $user->id)
                ->where('mode', $mode)
                ->lockForUpdate()
                ->first();
            if ($version !== null && ! hash_equals($existing?->formVersion() ?? 'new', $version)) {
                throw new H2hException('23', 'Kredensial sudah berubah. Muat ulang halaman agar kunci tidak terganti dua kali.');
            }
            $before = $existing ? [
                'mode' => $mode,
                'status' => $existing->isRevoked() ? 'revoked' : 'active',
                'revoked_at' => $existing->revoked_at?->toIso8601String(),
            ] : null;
            $issuedAt = now();

            $credential = ApiCredential::updateOrCreate(['user_id' => $user->id, 'mode' => $mode], [
                'api_key_hash' => hash('sha256', $key),
                'api_key_prefix' => substr($key, 0, 15),
                'secret' => $secret,
                'ip_whitelist' => $whitelist,
                'webhook_url' => $webhookUrl,
                'last_used_at' => null,
                'revoked_at' => null,
                'revoked_reason' => null,
            ]);

            // Catat langsung tanpa AdminAudit karena endpoint ini dipakai member/reseller.
            DB::table('audit_logs')->insert([
                'actor_id' => $user->id,
                'action' => 'api_credential.issued',
                'subject_type' => 'api_credential',
                'subject_id' => $credential->id,
                'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                'after' => json_encode([
                    'mode' => $mode,
                    'status' => 'active',
                    'revoked_at' => null,
                ], JSON_THROW_ON_ERROR),
                'ip' => $ip,
                'created_at' => $issuedAt,
            ]);

            DB::table('security_events')->insert([
                'event' => 'api.key_issued',
                'user_id' => $user->id,
                'ip' => $ip,
                'http_status' => 200,
                'created_at' => $issuedAt,
            ]);
        }, 3);

        return compact('key', 'secret', 'mode');
    }

    public function updateConnection(User $user, string $mode, array $whitelist, ?string $webhookUrl, string $version, ?string $ip = null): void
    {
        $this->validateWebhook($webhookUrl);
        if (! in_array($mode, ['sandbox', 'production'], true) || ($mode === 'production' && ! $whitelist)
            || count($whitelist) > 20 || array_filter($whitelist, fn ($value) => ! is_string($value) || ! filter_var($value, FILTER_VALIDATE_IP))) {
            throw new H2hException('23', 'Periksa mode dan alamat IP server.');
        }

        DB::transaction(function () use ($user, $mode, $whitelist, $webhookUrl, $version, $ip) {
            if (ActiveAccount::lock($user->id)->role !== 'member') {
                throw new H2hException('13', 'Pengaturan ini hanya untuk member.', 403);
            }
            $credential = $user->apiCredentials()->where('mode', $mode)->whereNull('revoked_at')
                ->lockForUpdate()->firstOrFail();
            if (! hash_equals($credential->formVersion(), $version)) {
                throw new H2hException('23', 'Pengaturan sudah berubah. Muat ulang halaman dan ulangi perubahan.');
            }
            $summary = static fn ($row) => json_encode(['mode' => $mode, 'ip_count' => count($row->ip_whitelist ?? []),
                'has_webhook' => filled($row->webhook_url)], JSON_THROW_ON_ERROR);
            $before = $summary($credential);
            $credential->fill(['ip_whitelist' => array_values(array_unique($whitelist)), 'webhook_url' => $webhookUrl]);
            if (! $credential->isDirty()) {
                return;
            }
            $credential->save();
            DB::table('audit_logs')->insert([
                'actor_id' => $user->id, 'action' => 'api_credential.settings_updated',
                'subject_type' => 'api_credential', 'subject_id' => $credential->id,
                'before' => $before, 'after' => $summary($credential), 'ip' => $ip, 'created_at' => now(),
            ]);
            DB::table('security_events')->insert([
                'event' => 'api.settings_updated', 'user_id' => $user->id, 'ip' => $ip,
                'http_status' => 200, 'created_at' => now(),
            ]);
        }, 3);
    }

    private function validateWebhook(?string $webhookUrl): void
    {
        if ($webhookUrl !== null && (! filter_var($webhookUrl, FILTER_VALIDATE_URL)
            || ! preg_match('~\Ahttps://[a-z0-9.-]+(?:/[a-zA-Z0-9_./-]*)?\z~D', $webhookUrl)
            || ! filter_var(parse_url($webhookUrl, PHP_URL_HOST), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new H2hException('23', 'Gunakan URL HTTPS publik tanpa port, kredensial, atau query string.');
        }
    }

    /** Dipanggil bersama pencabutan sesi, sesudah akun admin dikunci. */
    public function revokeForAdminReset(User $target, User $actor): void
    {
        if (DB::transactionLevel() === 0 || $target->role !== 'admin') {
            throw new H2hException('13', 'Pencabutan memerlukan transaksi reset admin.', 403);
        }
        $keys = $target->apiCredentials()->whereNull('revoked_at')->lockForUpdate()->get(['id', 'mode']);
        if ($keys->isEmpty()) {
            return;
        }
        $reason = $target->is($actor) ? 'admin_2fa_disabled' : 'admin_2fa_reset';
        $count = $target->apiCredentials()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
        AdminAudit::note($actor, 'account.admin_credentials_revoked', 'user', $target->id, [
            'reason' => $reason, 'modes' => $keys->pluck('mode')->all(), 'revoked' => $count,
        ]);
    }

    public function revoke(User $user, string $mode, ?string $reason = null, ?string $ip = null): ApiCredential
    {
        if (! $user->hasVerifiedEmail() || ! in_array($mode, ['production', 'sandbox'], true)) {
            throw new H2hException('13', 'Akun tidak dapat mengakses API.', 403);
        }

        $cleanReason = $reason !== null ? trim($reason) : null;
        if ($cleanReason === '') {
            $cleanReason = null;
        }

        return DB::transaction(function () use ($user, $mode, $cleanReason, $ip): ApiCredential {
            $credential = ApiCredential::where('user_id', $user->id)
                ->where('mode', $mode)
                ->lockForUpdate()
                ->first();

            if (! $credential) {
                throw (new ModelNotFoundException)->setModel(ApiCredential::class);
            }

            if ($credential->isRevoked()) {
                return $credential;
            }

            $revokedAt = now();
            $credential->forceFill([
                'revoked_at' => $revokedAt,
                'revoked_reason' => $cleanReason,
            ])->save();

            // Catat langsung tanpa AdminAudit karena endpoint ini dipakai member/reseller.
            DB::table('audit_logs')->insert([
                'actor_id' => $user->id,
                'action' => 'api_credential.revoked',
                'subject_type' => 'api_credential',
                'subject_id' => $credential->id,
                'before' => json_encode(['mode' => $mode, 'revoked_at' => null], JSON_THROW_ON_ERROR),
                'after' => json_encode([
                    'mode' => $mode,
                    'revoked_at' => $revokedAt->toIso8601String(),
                    'reason' => $cleanReason,
                ], JSON_THROW_ON_ERROR),
                'ip' => $ip,
                'created_at' => $revokedAt,
            ]);

            DB::table('security_events')->insert([
                'event' => 'api.key_revoked',
                'user_id' => $user->id,
                'ip' => $ip,
                'http_status' => 200,
                'created_at' => $revokedAt,
            ]);

            return $credential;
        }, 3);
    }
}
