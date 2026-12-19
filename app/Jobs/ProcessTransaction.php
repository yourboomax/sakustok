<?php

namespace App\Jobs;

use App\Services\TransactionProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class ProcessTransaction implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $transactionId, public ?int $checkAttemptId = null) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('transaction:'.$this->transactionId))->dontRelease()->expireAfter(90)];
    }

    public function handle(TransactionProcessor $processor): void
    {
        $processor->process($this->transactionId, $this->checkAttemptId ?? null);
    }
}
