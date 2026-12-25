<?php

namespace App\Console\Commands;

use App\Services\AdminAudit;
use App\Services\H2hException;
use App\Services\WebhookService;
use Illuminate\Console\Command;

class RecoverWebhookCommand extends Command
{
    protected $signature = 'webhooks:recover {id} {token} {--actor=} {--sender-stopped} {--retry-unknown} {--received}';

    protected $description = 'Pulihkan webhook setelah proses pengirim dipastikan berhenti.';

    public function handle(WebhookService $service): int
    {
        $id = (int) $this->option('actor');
        if (! $id || ! $this->option('sender-stopped')) {
            return self::FAILURE;
        }
        $code = (string) $this->secret('Kode autentikator admin', false);
        try {
            $service->recoverStopped(
                (int) $this->argument('id'), $this->argument('token'),
                $this->option('retry-unknown'), $this->option('received'), $id, $code
            );
        } catch (H2hException $error) {
            AdminAudit::note(null, 'webhook.recovery_denied', 'webhook_delivery', (int) $this->argument('id'),
                ['claimed_actor' => $id, 'reason' => $error->reason]);
            $this->error('Periksa proses, token, dan bukti penerimaan sebelum memulihkan webhook.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
