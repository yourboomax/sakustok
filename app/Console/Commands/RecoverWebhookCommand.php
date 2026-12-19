<?php

namespace App\Console\Commands;

use App\Services\WebhookService;
use Illuminate\Console\Command;

class RecoverWebhookCommand extends Command
{
    protected $signature = 'webhooks:recover {id} {token} {--sender-stopped} {--retry-unknown} {--received}';

    protected $description = 'Pulihkan webhook setelah proses pengirim dipastikan berhenti.';

    public function handle(WebhookService $service): int
    {
        if (! $this->option('sender-stopped') || ! $service->recoverStopped(
            (int) $this->argument('id'), $this->argument('token'),
            $this->option('retry-unknown'), $this->option('received')
        )) {
            $this->error('Periksa proses, token, dan bukti penerimaan sebelum memulihkan webhook.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
