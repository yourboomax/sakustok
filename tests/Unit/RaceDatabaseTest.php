<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\RaceDatabase;
use Tests\RaceTestCase;

class RaceDatabaseTest extends TestCase
{
    private const TCP = ['host' => '127.0.0.1', 'port' => '46120', 'unix_socket' => ''];

    #[TestWith(['127.0.0.1'])]
    #[TestWith(['::1'])]
    public function test_keeps_explicit_loopback_address(string $host): void
    {
        $this->assertSame([$host, 46120], RaceDatabase::mysqlEndpoint(['host' => $host] + self::TCP));
    }

    #[TestWith(['host', 'localhost'])]
    #[TestWith(['host', 'localhost.'])]
    #[TestWith(['host', '127.0.0.1;port=3306'])]
    #[TestWith(['host', ['127.0.0.1']])]
    #[TestWith(['host', false])]
    #[TestWith(['port', '0'])]
    #[TestWith(['port', '65536'])]
    #[TestWith(['port', '3306;host=localhost'])]
    #[TestWith(['unix_socket', '/tmp/mysql.sock'])]
    #[TestWith(['read', ['host' => 'localhost']])]
    #[TestWith(['write', ['port' => 3306]])]
    #[TestWith(['url', 'mysql://localhost/other'])]
    #[TestWith(['options', [1 => 'other']])]
    public function test_rejects_ambiguous_targets_without_io(string $key, mixed $value): void
    {
        $this->expectException(RuntimeException::class);
        RaceDatabase::mysqlEndpoint([$key => $value] + self::TCP);
    }

    #[TestWith([false, 'localhost'])]
    #[TestWith([true, 'localhost'])]
    #[TestWith([true, '::1'])]
    public function test_parent_and_child_validate_the_original_endpoint_before_boot(bool $child, string $host): void
    {
        $env = ['DB_HOST' => $host, 'DB_PORT' => '46120', 'DB_SOCKET' => ''];
        $previous = array_map('getenv', array_keys($env));
        try {
            foreach ($env as $key => $value) {
                putenv("$key=$value");
            }
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($host === 'localhost' ? 'loopback TCP' : 'berbeda dari induk');
            if ($child) {
                RaceDatabase::child(['mysql', 'race_test', 'private@46120', ['127.0.0.1', 46120]], webhooks: true);
            } else {
                new RaceDatabase('mysql', 'race_test', webhooks: false);
            }
        } finally {
            foreach (array_keys($env) as $i => $key) {
                putenv($previous[$i] === false ? $key : "$key=$previous[$i]");
            }
        }
    }

    #[TestWith(['LARAVEL_PARALLEL_TESTING'])]
    #[TestWith(['TEST_TOKEN'])]
    #[TestWith(['LARAVEL_PARALLEL_TESTING', 'TEST_TOKEN'])]
    public function test_rejects_parallel_flags_before_boot_or_temp_file(string ...$keys): void
    {
        $case = new class('unused') extends RaceTestCase
        {
            protected const WEBHOOK_QUEUE = true;
        };
        $server = $_SERVER;
        try {
            foreach ($keys as $key) {
                $_SERVER[$key] = '1';
            }
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Jalankan tes konkurensi secara serial');
            $case->createApplication();
        } finally {
            $_SERVER = $server;
            $this->assertNull((new \ReflectionProperty(RaceTestCase::class, 'temp'))->getValue($case));
            $this->assertFalse((new \ReflectionProperty(RaceTestCase::class, 'race'))->isInitialized($case));
        }
    }

    public function test_child_rejects_parallel_environment_before_boot(): void
    {
        $env = $_ENV;
        try {
            $_ENV['LARAVEL_PARALLEL_TESTING'] = '1';
            $_ENV['TEST_TOKEN'] = '2';
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Jalankan tes konkurensi secara serial');
            RaceDatabase::child(['sqlite', ':memory:', null, null], webhooks: true);
        } finally {
            $_ENV = $env;
        }
    }
}
