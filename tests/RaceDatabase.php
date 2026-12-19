<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

final class RaceDatabase
{
    private readonly ?array $endpoint;

    public function __construct(
        private readonly string $driver,
        private readonly string $database,
        private readonly bool $webhooks,
        private ?string $server = null,
    ) {
        $this->endpoint = $driver === 'mysql' ? self::mysqlEnvironment() : null;
    }

    public static function assertSerial(): void
    {
        foreach (['LARAVEL_PARALLEL_TESTING', 'TEST_TOKEN'] as $key) {
            if (isset($_SERVER[$key]) || isset($_ENV[$key]) || getenv($key) !== false) {
                throw new RuntimeException('Jalankan tes konkurensi secara serial tanpa pengelolaan DB paralel.');
            }
        }
    }

    public static function mysqlEnvironment(): array
    {
        $socket = getenv('DB_SOCKET');

        return self::mysqlEndpoint([
            'host' => getenv('DB_HOST'), 'port' => getenv('DB_PORT'),
            'unix_socket' => $socket === false ? '' : $socket,
        ]);
    }

    // Validasi tanpa membuka PDO. Jangan mengubah localhost (socket) menjadi alamat TCP.
    public static function mysqlEndpoint(array $connection): array
    {
        $host = $connection['host'] ?? null;
        $port = $connection['port'] ?? null;
        if (! in_array($host, ['127.0.0.1', '::1'], true)
            || (! is_int($port) && ! is_string($port))
            || ! preg_match('/^[1-9][0-9]{0,4}$/D', (string) $port) || (int) $port > 65535
            || ($connection['unix_socket'] ?? '') !== '' || isset($connection['read']) || isset($connection['write'])
            || isset($connection['url']) || ! empty($connection['options'])) {
            throw new RuntimeException('Gunakan alamat loopback TCP dan port eksplisit untuk MySQL uji.');
        }

        return [$host, (int) $port];
    }

    public function configure(Application $app): void
    {
        // Pasang sebelum provider dapat meresolusi DB atau menyimpan koneksi queue.
        $app->beforeBootstrapping(LoadConfiguration::class, static function (Application $app) {
            if ($app->configurationIsCached()) {
                throw new RuntimeException('Tes konkurensi memerlukan konfigurasi tanpa cache.');
            }
        });
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app) {
            self::assertSerial();
            $driver = config('database.default');
            if (! $app->environment('testing') || $driver !== $this->driver || ! in_array($driver, ['sqlite', 'mysql'], true)
                || $app->configurationIsCached() || $app->resolved('db') || $app->resolved('queue')) {
                throw new RuntimeException('Lingkungan tes konkurensi tidak terisolasi.');
            }
            $connection = config("database.connections.$driver");
            $connection['url'] = null;
            if ($connection['driver'] !== $driver || isset($connection['read']) || isset($connection['write'])) {
                throw new RuntimeException('Gunakan satu koneksi uji tanpa pemisahan baca dan tulis.');
            }
            if ($driver === 'mysql') {
                if (self::mysqlEndpoint($connection) !== $this->endpoint || $connection['database'] !== $this->database
                    || ! preg_match('/^[A-Za-z0-9_-]+$/D', $this->database)) {
                    throw new RuntimeException('Gunakan MySQL lokal khusus tes.');
                }
            } elseif ($this->database !== ':memory:' && (is_link($this->database) || realpath($this->database) !== $this->database)) {
                throw new RuntimeException('Berkas SQLite uji tidak sesuai.');
            }
            $connection['database'] = $this->database;
            config([
                'database.connections' => [$driver => $connection],
                'queue.default' => $this->webhooks ? 'database' : 'sync',
                'queue.connections.database' => [
                    'driver' => 'database', 'connection' => $driver, 'table' => 'jobs',
                    'queue' => 'default', 'retry_after' => 90, 'after_commit' => false,
                ],
                'cache.default' => 'array', 'session.driver' => 'array',
            ]);
        });
    }

    public function verify(): void
    {
        $config = config("database.connections.$this->driver");
        if (DB::getDefaultConnection() !== $this->driver || $config['database'] !== $this->database || $config['url'] !== null
            || ($this->driver === 'mysql' && self::mysqlEndpoint($config) !== $this->endpoint)) {
            throw new RuntimeException('Konfigurasi database uji berubah.');
        }
        $db = DB::connection();
        $driver = $db->getDriverName();
        if ($db->getReadPdo() !== $db->getPdo() || $db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) !== $driver) {
            throw new RuntimeException('Identitas database uji tidak cocok.');
        }
        if ($driver === 'sqlite') {
            $file = $db->selectOne('PRAGMA database_list')->file;
            $matches = $this->database === ':memory:' ? $file === '' : $file !== '' && realpath($file) === $this->database;
        } else {
            $row = $db->selectOne('SELECT DATABASE() AS db, @@port AS port, @@datadir AS directory');
            $server = $row->directory.'@'.$row->port;
            $this->server ??= $server;
            $matches = $row->db === $this->database && (int) $row->port === (int) $db->getConfig('port')
                && $server === $this->server;
        }
        if (! $matches || $driver !== $this->driver || $db->getName() !== $driver || $db->getDatabaseName() !== $this->database) {
            throw new RuntimeException('Identitas database uji tidak cocok.');
        }
        if ($this->webhooks) {
            if (config('queue.default') !== 'database' || config('queue.connections.database.connection') !== $driver
                || config('queue.connections.database.table') !== 'jobs') {
                throw new RuntimeException('Konfigurasi antrean uji tidak cocok.');
            }
            $queue = Queue::connection();
            if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== $db
                || (new \ReflectionProperty($queue, 'table'))->getValue($queue) !== 'jobs') {
                throw new RuntimeException('Antrean harus memakai tabel jobs pada koneksi uji.');
            }
        }
    }

    public function popWebhook(): ?DatabaseJob
    {
        $this->verify();

        return Queue::pop('webhooks');
    }

    public function target(): array
    {
        $this->verify();

        return [$this->driver, $this->database, $this->server, $this->endpoint];
    }

    public static function child(array $target, bool $webhooks): self
    {
        self::assertSerial();
        [$driver, $database, $server, $endpoint] = $target;
        if ($driver === 'mysql' && ! $server) {
            throw new RuntimeException('Identitas server induk wajib tersedia.');
        }

        $child = new self($driver, $database, $webhooks, $server);
        if ($child->endpoint !== $endpoint) {
            throw new RuntimeException('Alamat DB anak berbeda dari induk.');
        }

        return $child;
    }
}
