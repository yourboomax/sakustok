<?php

namespace App\Console\Commands;

use App\Services\LedgerInspection;
use Illuminate\Console\Command;
use Throwable;

final class CheckLedger extends Command
{
    protected $signature = 'h2h:check-ledger';

    protected $description = 'Hitung selisih jurnal dan referensi dari satu snapshot lokal tanpa mengubah saldo';

    public function handle(LedgerInspection $inspection): int
    {
        try {
            $counts = $inspection->counts();
        } catch (Throwable) {
            $this->error('Jurnal tidak dapat diperiksa. Periksa skema, dukungan fungsi jendela dan format audit.');

            return self::INVALID;
        }
        foreach ($counts as $name => $count) {
            $this->line($name.'='.$count);
        }

        return array_sum($counts) === 0 ? self::SUCCESS : self::FAILURE;
    }
}
