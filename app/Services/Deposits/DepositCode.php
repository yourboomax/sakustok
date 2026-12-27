<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Services\H2hException;

class DepositCode
{
    /** Pratinjau tidak memesan angka. Indeks unik mengamankan persaingan saat dua pihak mengonfirmasi. */
    public function choose(string $environment, string $method, int $base): int
    {
        $max = min(999, 10_000_000 - $base);
        if ($max < 1) {
            throw new H2hException('23', 'Kurangi nominal untuk menyertakan kode unik.');
        }
        $taken = Deposit::where('environment', $environment)->where('method', $method)
            ->whereBetween('reserved_total', [$base + 1, $base + $max])->pluck('reserved_total')->flip();
        $offset = random_int(0, $max - 1);
        for ($step = 0; $step < $max; $step++) {
            $code = 1 + ($offset + $step) % $max;
            if (! isset($taken[$base + $code])) {
                return $code;
            }
        }

        throw new H2hException('23', 'Semua kode pembayaran untuk nominal ini sedang digunakan. Pilih nominal lain.', 409);
    }
}
