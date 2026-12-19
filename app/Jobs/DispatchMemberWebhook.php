<?php

namespace App\Jobs;

use App\Services\WebhookService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DispatchMemberWebhook implements ShouldQueue
{
    use Queueable;

    // Izinkan reservasi ulang bila proses mati sebelum klaim. Retry HTTP diatur WebhookService.
    public int $tries = 3;

    public function __construct(public int $deliveryId) {}

    public function handle(WebhookService $service): void
    {
        $service->deliver($this->deliveryId);
    }
}
