<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\RaceDatabase;

class RaceIsolationTest extends TestCase
{
    // Tanpa bootstrap Laravel di proses ini. DB_URL hanya menunjuk sentinel sekali pakai.
    public function test_inherited_database_and_queue_cannot_redirect_race_tests(): void
    {
        RaceDatabase::assertSerial();
        $mysql = getenv('DB_CONNECTION') === 'mysql';
        if ($mysql) {
            RaceDatabase::mysqlEnvironment();
        }
        $path = tempnam(sys_get_temp_dir(), 'sentinel');
        $this->assertNotFalse($path);
        $this->assertFalse(is_link($path));
        $path = realpath($path);
        $this->assertNotFalse($path);
        try {
            $b = new PDO('sqlite:'.$path);
            foreach (['jobs', 'sentinel_jobs'] as $table) {
                $b->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, queue TEXT, payload TEXT,
                    attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)");
                $b->exec("INSERT INTO $table VALUES (101, 'webhooks', '{}', 4, NULL, 1, 1), (102, 'webhooks', '{}', 6, 42, 1, 1)");
            }
            $b = null;
            $hash = hash_file('sha256', $path);
            $url = 'sqlite:///'.rawurlencode($path);
            $this->assertSame($path, (new ConfigurationUrlParser)->parseConfiguration(['url' => $url])['database']);

            // Dengan MySQL, tes pemasok juga menjalankan pengirim dan callback dalam proses terpisah.
            // Hanya dua kelas terlindungi ini yang boleh menerima URL sentinel.
            $process = new Process([
                PHP_BINARY, 'vendor/bin/phpunit', '--do-not-cache-result', '--colors=never',
                '--filter', 'test_concurrent_transport.*#1|test_check_interrupted_before_upload_releases_the_lock',
                'tests/Feature/WebhookRaceTest.php', 'tests/Feature/SupplierRaceTest.php',
            ], dirname(__DIR__, 2), [
                'APP_ENV' => 'testing', 'DB_CONNECTION' => $mysql ? 'mysql' : 'sqlite',
                'DB_DATABASE' => $mysql ? getenv('DB_DATABASE') : ':memory:',
                'DB_URL' => $url, 'DB_QUEUE_CONNECTION' => $mysql ? 'sqlite' : 'mysql',
                'DB_QUEUE_TABLE' => 'sentinel_jobs',
            ]);
            $process->setTimeout(90)->run();
            clearstatcache(true);
            $this->assertFileExists($path);
            $this->assertSame($hash, hash_file('sha256', $path));
            $b = new PDO('sqlite:'.$path);
            foreach (['jobs', 'sentinel_jobs'] as $table) {
                $this->assertSame([[101, 'webhooks', '{}', 4, null, 1, 1], [102, 'webhooks', '{}', 6, 42, 1, 1]],
                    $b->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_NUM));
            }
            $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
            $this->assertStringContainsString('OK (2 tests,', $process->getOutput());
        } finally {
            if ($mysql) {
                // Subproses sudah melakukan rollback skema MySQL yang dipakai bersama.
                RefreshDatabaseState::$migrated = false;
            }
            $b = null;
            clearstatcache(true);
            if (! is_link($path) && realpath($path) === $path) {
                unlink($path);
            }
        }
    }
}
