<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

// Kunci sesi, bukan lease. Satu pesanan mencakup juga callback seller terdahulu.
final class DigiflazzSendLock
{
    private ?Closure $unlock = null;

    private ?PDO $owner = null;

    private Connection $connection;

    private bool $handedOff = false;

    private bool $releaseFailed = false;

    public function callback(int $orderId, Closure $apply): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->acquire($orderId);
            try {
                $saved = DB::transaction(function () use ($orderId, $apply) {
                    // BEGIN dapat memicu reconnect, termasuk pada retry 40001.
                    if (! $this->owns($orderId)) {
                        return false;
                    }
                    $apply();

                    return true;
                }, 3);
                if ($saved) {
                    return;
                }
            } finally {
                $this->release();
            }
            // Ambil ulang di luar transaksi. Belum ada baris yang dibaca atau ditulis.
        }

        throw new H2hException('99', 'Sesi penerima callback berubah.', 503);
    }

    public function permit(int $orderId, Closure $allowed): bool
    {
        $this->acquire($orderId);
        $this->handedOff = $allowed() && $this->owns($orderId);

        return $this->handedOff;
    }

    public function needsReconciliation(string $result): bool
    {
        return $this->handedOff && $this->releaseFailed && $result === 'pending';
    }

    private function owns(int $orderId): bool
    {
        if ($this->owner === null) {
            return $this->unlock !== null; // SQLite memakai kunci berkas.
        }
        $db = DB::connection();
        if ($db !== $this->connection || $db->getRawPdo() !== $this->owner) {
            return false;
        }
        // PDO langsung agar pemeriksaan ini sendiri tidak diulang di sesi baru.
        $sql = $db->getDriverName() === 'pgsql'
            ? "select 1 from pg_locks where pid = pg_backend_pid() and locktype = 'advisory' and granted
                and classid = ({$orderId}::bigint >> 32)::oid and objid = ({$orderId}::bigint & 4294967295)::oid and objsubid = 1"
            : "select is_used_lock('".self::name($orderId)."') = connection_id()";

        try {
            return (int) $this->owner->query($sql)->fetchColumn() === 1;
        } catch (Throwable) {
            return false;
        }
    }

    private function acquire(int $orderId): void
    {
        $db = DB::connection();
        $this->connection = $db;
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

        $db->reconnectIfMissingConnection();
        $pdo = $db->getPdo();
        $name = self::name($orderId);
        if ($db->getDriverName() === 'pgsql') {
            // Advisory lock PostgreSQL per basis data. Jangan menunggu tanpa batas: 20 detik seperti GET_LOCK.
            $deadline = microtime(true) + 20;
            while (! $pdo->query("select pg_try_advisory_lock($orderId)")->fetchColumn()) {
                if (microtime(true) >= $deadline) {
                    throw new H2hException('99', 'Kunci pengiriman tidak tersedia.', 503);
                }
                usleep(100_000);
            }
            $this->unlock = static fn () => $pdo->query("select pg_advisory_unlock($orderId)")->fetchColumn();
        } elseif (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)
            && (int) $pdo->query("select get_lock('$name', 20)")->fetchColumn() === 1) {
            $this->unlock = static fn () => $pdo->query("select release_lock('$name')")->fetchColumn();
        } else {
            // Jangan balas sukses untuk callback yang belum tersimpan.
            throw new H2hException('99', 'Kunci pengiriman tidak tersedia.', 503);
        }
        $this->owner = $pdo;
    }

    /**
     * Nama GET_LOCK berlaku untuk seluruh server MySQL. Prefiks lingkungan aplikasi dan nama basis
     * data mencegah staging dan produksi yang berbagi server saling mengunci. Maksimal 64 karakter.
     */
    public static function name(int $orderId): string
    {
        $scope = substr(hash('sha256', config('app.env').'|'.DB::connection()->getDatabaseName()), 0, 16);

        return 'sakustok.'.$scope.'.dgf.'.$orderId;
    }

    public function release(): void
    {
        if ($this->unlock === null) {
            return;
        }
        try {
            $released = (bool) ($this->unlock)();
        } catch (Throwable) {
            // Jangan batalkan progress HTTP atau timpa respons yang sudah diterima.
            $released = false;
        }
        $this->unlock = null;
        if (! $released) {
            $this->releaseFailed = true;
            // Buang hanya sesi lama yang mungkin masih memegang kunci.
            if ($this->owner !== null && $this->connection->getRawPdo() === $this->owner) {
                $this->connection->disconnect();
            }
        }
        $this->owner = null;
    }
}
