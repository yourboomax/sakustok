<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use Closure;
use Illuminate\Support\Facades\DB;

// Kunci sesi, bukan lease. Satu pesanan mencakup juga callback seller terdahulu.
final class DigiflazzSendLock
{
    private ?Closure $unlock = null;

    public function acquire(int $orderId): void
    {
        $db = DB::connection();
        if ($db->getDriverName() === 'sqlite') {
            // SQLite berbasis berkas berbagi direktori DB. Batasi jumlah berkas kunci.
            $path = $db->getDatabaseName();
            $file = $path === ':memory:' ? tmpfile() : fopen($path.'.digiflazz.'.($orderId % 256), 'c');
            if (! $file || ! flock($file, LOCK_EX)) {
                throw new H2hException('99', 'Kunci pengiriman tidak tersedia.', 503);
            }
            $this->unlock = static fn () => fclose($file);

            return;
        }

        $pdo = $db->getPdo();
        $name = 'sakustok.digiflazz.'.$orderId;
        if ($db->getDriverName() === 'pgsql') {
            $pdo->query("select pg_advisory_lock($orderId)")->closeCursor();
            $this->unlock = static fn () => $pdo->query("select pg_advisory_unlock($orderId)")->closeCursor();
        } elseif (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)
            && (int) $pdo->query("select get_lock('$name', 20)")->fetchColumn() === 1) {
            $this->unlock = static fn () => $pdo->query("select release_lock('$name')")->closeCursor();
        } else {
            // Jangan balas sukses untuk callback yang belum tersimpan.
            throw new H2hException('99', 'Kunci pengiriman tidak tersedia.', 503);
        }
    }

    public function release(): void
    {
        if ($this->unlock !== null) {
            ($this->unlock)();
            $this->unlock = null;
        }
    }
}
