<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use RuntimeException;

abstract class RaceTestCase extends TestCase
{
    use DatabaseMigrations;

    protected const WEBHOOK_QUEUE = false;

    protected RaceDatabase $race;

    private ?string $temp = null;

    public function createApplication()
    {
        RaceDatabase::assertSerial();
        // Baca target eksplisit dari proses tes sebelum dotenv aplikasi dimuat.
        $database = getenv('DB_DATABASE');
        if (getenv('DB_CONNECTION') === 'sqlite') {
            $database = ':memory:';
            if (static::WEBHOOK_QUEUE) {
                $path = tempnam(sys_get_temp_dir(), 'webhook');
                if (! $path || ! realpath($path) || is_link($path)) {
                    throw new RuntimeException('Gagal membuat berkas SQLite uji.');
                }
                $database = $this->temp = realpath($path);
            }
        }

        $this->race = new RaceDatabase(getenv('DB_CONNECTION'), $database, static::WEBHOOK_QUEUE);
        $app = require __DIR__.'/../bootstrap/app.php';
        $this->race->configure($app);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function runDatabaseMigrations(): void
    {
        // Seperti DatabaseMigrations, tetapi periksa ulang juga sebelum dikosongkan.
        $this->race->verify();
        $this->refreshTestDatabase();
        $this->race->verify();
        $this->beforeApplicationDestroyed(function () {
            RefreshDatabaseState::$migrated = false;
            $this->race->verify();
            // down() sengaja menolak bila ada bukti atau persetujuan. Basis data uji dikosongkan langsung.
            $this->artisan('db:wipe', ['--force' => true])->assertSuccessful();
        });
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            clearstatcache(true);
            if ($this->temp !== null && ! is_link($this->temp) && realpath($this->temp) === $this->temp) {
                unlink($this->temp);
            }
        }
    }
}
