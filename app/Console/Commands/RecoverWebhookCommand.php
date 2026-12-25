<?php

namespace App\Console\Commands;

use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\TwoFactorFailed;
use App\Services\WebhookService;
use Illuminate\Console\Command;

class RecoverWebhookCommand extends Command
{
    protected $signature = 'webhooks:recover {id} {token} {--actor=} {--sender-stopped} {--retry-unknown} {--received}';

    protected $description = 'Pulihkan webhook setelah proses pengirim dipastikan berhenti.';

    public function handle(WebhookService $service): int
    {
        $id = filter_var($this->option('actor'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $target = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $id || ! $target || ! $this->option('sender-stopped')) {
            AdminAudit::cli($this->getName(), 'webhook.recovery_denied', 'webhook_delivery', $target ?: 0, null, 'denied',
                ! $target ? 'invalid_target' : (! $id ? 'missing_actor' : 'missing_attestation'), ['claimed_actor' => $id ?: null]);
            $this->error('Periksa ID pengiriman, --actor dan konfirmasi --sender-stopped.');

            return self::FAILURE;
        }
        $code = (string) $this->secret('Kode autentikator admin', false);
        try {
            $service->recoverStopped(
                (int) $this->argument('id'), $this->argument('token'),
                $this->option('retry-unknown'), $this->option('received'), $id, $code
            );
        } catch (H2hException $error) {
            AdminAudit::cli($this->getName(), 'webhook.recovery_denied', 'webhook_delivery', $target, null, 'denied',
                $error instanceof TwoFactorFailed ? 'invalid_otp' : $error->reason, ['claimed_actor' => $id]);
            $this->error('Periksa proses, token, dan bukti penerimaan sebelum memulihkan webhook.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
