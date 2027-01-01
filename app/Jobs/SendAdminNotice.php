<?php

namespace App\Jobs;

use App\Mail\AdminNoticeMail;
use App\Models\User;
use App\Services\AdminNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

final class SendAdminNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 20;

    public array $backoff = [30, 120];

    public function __construct(public int $eventId, public int $adminId) {}

    public function handle(): void
    {
        if (! config('h2h.admin_notifications')) {
            return;
        }
        $event = DB::table('admin_notifications')->find($this->eventId);
        $recipient = User::find($this->adminId);
        if (! $event || ! $recipient || ! ($item = AdminNotifications::email($event, $recipient))) {
            return;
        }

        try {
            Mail::to($recipient->email)->send(new AdminNoticeMail($item));
        } catch (Throwable) {
            throw new RuntimeException('Pengiriman notifikasi admin gagal.');
        }
    }
}
