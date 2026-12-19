<?php

namespace Tests\Unit;

use App\Services\H2hException;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\DigiflazzSendLock;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DigiflazzSendLockTest extends TestCase
{
    private MySqlConnection $connection;

    private int $acquired = 0;

    private int $released = 0;

    private bool $owner = true;

    private bool $dead = false;

    private bool $releaseThrows = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['h2h.testing' => false, 'h2h.username' => 'buyer-a', 'h2h.key' => 'dummy']);
        $this->connection = new MySqlConnection($this->writer(), 'synthetic', '', ['driver' => 'mysql']);
        DB::shouldReceive('connection')->andReturn($this->connection);
    }

    // Tidak ada DSN, socket atau server. Kueri kunci berjalan pada PDO tiruan.
    private function writer(): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->method('rollBack')->willReturn(true);
        $pdo->method('commit')->willReturn(true);
        $pdo->method('query')->willReturnCallback(function ($sql) {
            if (str_contains($sql, 'get_lock(')) {
                $this->acquired++;
                $value = 1;
            } elseif (str_contains($sql, 'is_used_lock(')) {
                if ($this->dead) {
                    throw new PDOException('session lost');
                }
                $value = (int) $this->owner;
            } elseif (str_contains($sql, 'release_lock(')) {
                $this->released++;
                if ($this->releaseThrows || $this->dead) {
                    throw new PDOException('release failed');
                }
                $value = (int) $this->owner;
            } else {
                $this->fail('Kueri tidak dikenal');
            }
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('fetchColumn')->willReturn($value);

            return $statement;
        });

        return $pdo;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_callback_reacquires_before_write_even_on_transaction_retry(bool $retry): void
    {
        $writes = 0;
        $begins = 0;
        $this->connection->beforeStartingTransaction(function () use (&$begins, $retry) {
            if (++$begins === ($retry ? 2 : 1)) {
                $this->connection->setPdo($this->writer());
            }
        });
        DB::shouldReceive('transaction')->twice()->andReturnUsing($this->connection->transaction(...));
        (new DigiflazzSendLock)->callback(7, function () use (&$writes, $retry) {
            $this->assertSame(1, $this->connection->transactionLevel());
            $this->assertSame(1, $this->acquired - $this->released);
            $writes++;
            if ($retry && $writes === 1) {
                throw new PDOException('retry', 40001);
            }
            $this->assertSame(2, $this->acquired);
        });
        $this->assertSame([$retry ? 2 : 1, 2, 2], [$writes, $this->acquired, $this->released]);
    }

    public function test_callback_never_acknowledges_an_unowned_transaction(): void
    {
        $this->owner = false;
        $this->connection->setReconnector(fn ($db) => $db->setPdo($this->writer()));
        DB::shouldReceive('transaction')->times(3)->andReturnUsing(fn ($apply) => $apply());
        $this->expectException(H2hException::class);
        (new DigiflazzSendLock)->callback(7, fn () => $this->fail('Tidak boleh menulis'));
    }

    public function test_release_failure_does_not_repeat_a_committed_callback(): void
    {
        $this->releaseThrows = true;
        DB::shouldReceive('transaction')->once()->andReturnUsing($this->connection->transaction(...));
        $writes = 0;
        (new DigiflazzSendLock)->callback(7, function () use (&$writes) {
            $writes++;
        });
        $this->assertSame(1, $writes);
        $this->assertSame(1, $this->released);
        $this->assertNull($this->connection->getRawPdo());
    }

    public function test_release_of_old_session_leaves_replacement_usable(): void
    {
        $this->releaseThrows = true;
        $lock = new DigiflazzSendLock;
        $replacement = $this->writer();
        $this->assertTrue($lock->permit(7, fn () => true));
        $this->connection->setPdo($replacement);
        $lock->release();
        $lock->release();
        $this->assertSame(1, $this->released);
        $this->assertSame($replacement, $this->connection->getRawPdo());
        $this->assertTrue($lock->needsReconciliation('pending'));
    }

    #[TestWith(['changed'])]
    #[TestWith(['unowned'])]
    #[TestWith(['dead'])]
    #[TestWith(['conflict'])]
    public function test_last_read_cannot_authorize_a_stale_send(string $failure): void
    {
        Http::fake();
        $lock = new DigiflazzSendLock;
        $result = (new DigiflazzDriver)->sendGuarded(['ref_id' => 'BACKUP'], 7, $lock, function () use ($failure) {
            if ($failure === 'changed') {
                $this->connection->setPdo($this->writer());
            }
            $this->owner = $failure !== 'unowned';
            $this->dead = $failure === 'dead';

            return $failure !== 'conflict';
        });
        Http::assertNothingSent();
        $this->assertNull($result);
        $this->assertFalse($lock->needsReconciliation('pending'));
        $this->assertSame(1, $this->released);
    }

    #[TestWith([true, '54'])]
    #[TestWith([true, '00'])]
    #[TestWith([false, '54'])]
    #[TestWith([false, '00'])]
    #[TestWith([true, null])]
    #[TestWith([false, null])]
    public function test_release_failure_cannot_replace_transport_result(bool $progress, ?string $rc): void
    {
        $this->releaseThrows = true;
        $lock = new DigiflazzSendLock;
        $data = ['ref_id' => 'B', 'rc' => $rc, 'status' => $rc === '00' ? 'Sukses' : 'Gagal'];
        Http::fake(function ($request, $options) use ($progress, $data, $rc) {
            if ($progress) {
                $options['progress'](0, 0, 1, 0);
                $this->assertSame(0, $this->released);
                $options['progress'](0, 0, 1, 1);
                $this->assertSame(1, $this->released);
            }

            return $rc === null ? Http::failedConnection()($request) : Http::response(['data' => $data]);
        });
        $result = (new DigiflazzDriver)->sendGuarded(['ref_id' => 'B'], 7, $lock, fn () => true);
        $this->assertSame($rc === null ? ['error' => 'network'] : $data, $result);
        $this->assertTrue($lock->needsReconciliation('pending'));
        $this->assertFalse($lock->needsReconciliation('success'));
        $this->assertFalse($lock->needsReconciliation('failed'));
        $this->assertSame(1, $this->released);
        $this->assertNull($this->connection->getRawPdo());
    }
}
