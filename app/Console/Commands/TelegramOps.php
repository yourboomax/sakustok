<?php

namespace App\Console\Commands;

use App\Services\TelegramAlerts;
use Illuminate\Console\Command;

class TelegramOps extends Command
{
    protected $signature = 'h2h:telegram {--dry-run} {--status} {--retry-failed : Periksa kembali kegagalan terminal pada jadwal berikutnya}';

    protected $description = 'Periksa insiden operasional dan notifikasi Telegram';

    public function handle(TelegramAlerts $alerts): int
    {
        $result = $alerts->run($this->option('dry-run'), $this->option('status'), $this->option('retry-failed'));
        $this->line($result);

        return in_array($result, ['ditolak', 'dibatasi', 'gagal jaringan'], true)
            || str_starts_with($result, 'Konfigurasi') ? self::FAILURE : self::SUCCESS;
    }
}
