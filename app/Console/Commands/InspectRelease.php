<?php

namespace App\Console\Commands;

use App\Services\ReleaseInspection;
use Illuminate\Console\Command;

final class InspectRelease extends Command
{
    protected $signature = 'h2h:inspect-release {sha : SHA penuh yang diharapkan}';

    protected $description = 'Periksa penanda, aset, migrasi, rute dan hitungan lokal tanpa menulis data atau memanggil penyedia';

    public function handle(ReleaseInspection $inspection): int
    {
        $report = $inspection->inspect($this->argument('sha'));
        $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return $report['counts'] !== null && ! in_array(false, $report['checks'], true) ? self::SUCCESS : self::FAILURE;
    }
}
