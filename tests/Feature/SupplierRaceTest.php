<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionAttempt;
use App\Models\User;
use App\Services\AdminTransactionService;
use App\Services\CredentialService;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\RaceTestCase;

class SupplierRaceTest extends RaceTestCase
{
    private Transaction $order;

    private TransactionProcessor $processor;

    private array $posts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $user = User::factory()->create();
        app(CredentialService::class)->issue($user, 'production', [], 'https://example.org/hook');
        app(WalletService::class)->creditDeposit($user->id, 1, 20000);
        $this->order = app(TransactionService::class)->create($user, [
            'ref_id' => 'INV-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001',
        ]);
        // Gunakan driver HTTP hanya dengan identitas fiktif dan transport palsu.
        config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'buyer-a',
            'h2h.key' => 'dummy', 'h2h.callback_secret' => 'test-only']);
        DB::table('settings')->where('key', 'trading_mode')->update(['value' => 'live']);
        $this->order->update(['environment' => 'live']);
        $this->processor = app(TransactionProcessor::class);
        $this->atSecond(0);
    }

    private function atSecond(int $seconds): void
    {
        $this->travelTo($this->order->created_at->addSeconds($seconds));
    }

    private function supplier(callable $reply, int $checkHttpStatus = 200, bool $upload = true): void
    {
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function (Request $request, array $options) use ($reply, $checkHttpStatus, $upload) {
            if ($upload && isset($options['progress'])) {
                $options['progress'](0, 0, 1, 1);
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame('POST', $request->method());
            $this->posts[] = $request['ref_id'];
            $data = $reply(count($this->posts), $this->order->attempts()->latest('id')->firstOrFail()->request);

            return $data === null ? Http::failedConnection()($request) : Http::response(['data' => $data], count($this->posts) === 1 ? 200 : $checkHttpStatus);
        }]);
    }

    private function sendCallback(array $request, string $rc): void
    {
        $status = match ($rc) {
            '00' => 'Sukses',
            '03' => 'Pending',
            default => 'Gagal',
        };
        $body = json_encode(['data' => [...$request, 'status' => $status, 'rc' => $rc, 'sn' => 'OK']]);
        $connection = DB::getDefaultConnection();
        $callback = $connection;
        if (DB::getDriverName() !== 'sqlite') {
            $callback = 'callback';
            config(['database.connections.callback' => config('database.connections.'.$connection)]);
            $this->assertNotSame(DB::getPdo(), DB::connection($callback)->getPdo());
        }
        DB::usingConnection($callback, fn () => $this->call('POST', '/api/callbacks/digiflazz', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $body, 'test-only'),
        ], $body)->assertOk());
    }

    // MySQL: jalankan kernel callback dalam proses lain dan tunggu komit sebenarnya.
    private function concurrentCallback(array $request, string $rc): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->sendCallback($request, $rc);

            return;
        }
        $child = $this->supplierProcess($request, $rc);
        $child->mustRun();
        $this->assertNotSame((int) DB::selectOne('select connection_id() as id')->id, (int) $child->getOutput());
    }

    private function supplierProcess(array $request, string $rc): Process
    {
        $this->assertSame('InnoDB', DB::selectOne("select engine as engine from information_schema.tables where table_schema = database() and table_name = 'transactions'")->engine);
        $child = new Process([PHP_BINARY, base_path('tests/supplier-process.php')], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);
        $child->setInput(json_encode([$this->race->target(), now()->toDateTimeString(), $request, $rc])."\n");

        return $child->setTimeout(30);
    }

    private function outcome(string $status, int $posts): void
    {
        $this->assertSame([
            $status, $posts, 1, (int) ($status === 'failed'), (int) ($status !== 'pending'),
            $status === 'failed' ? 20000 : 500,
        ], [
            $this->order->refresh()->status, count($this->posts), BalanceMutation::where('type', 'purchase')->count(),
            BalanceMutation::where('type', 'refund')->count(), DB::table('webhook_deliveries')->count(), Balance::first()->amount,
        ], 'status, POST, debit, refund, webhook, saldo');
    }

    public static function permutations(): iterable
    {
        foreach ([899, 900, 901] as $second) {
            foreach ([false, true] as $backup) {
                foreach (['03', 'timeout'] as $reply) {
                    foreach (['callback', 'response'] as $first) {
                        yield "$second backup=".(int) $backup." $reply $first" => [$second, $backup, $reply, $first];
                    }
                }
            }
        }
    }

    #[DataProvider('permutations')]
    public function test_failure_and_nonfinal_response(int $second, bool $backup, string $reply, string $first): void
    {
        if ($backup) {
            Product::where('sku', 'ML86')->firstOrFail()->sellers()->create([
                'buyer_sku_code' => 'BACKUP', 'priority' => 999, 'cost' => 18500,
            ]);
        }
        $this->atSecond(899);
        $this->supplier(function ($n, $request) use ($reply, $first) {
            if ($n === 2) {
                $this->assertSame('BACKUP', $request['buyer_sku_code']);

                return [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'OK'];
            }
            if ($first === 'callback') {
                $this->sendCallback($request, '02');
            }

            return $reply === '03' ? [...$request, 'status' => 'Pending', 'rc' => '03'] : null;
        });
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        $this->sendCallback($attempt->request, '02');
        $this->atSecond($second);
        $this->processor->process($this->order->id);
        $this->atSecond(902);
        $this->processor->poll();
        $this->processor->process($this->order->id);
        $success = $backup && $second <= 900;
        $this->outcome($success ? 'success' : 'failed', $success ? 2 : 1);
        $this->assertSame($this->posts, array_values(array_unique($this->posts)));
        $this->assertDatabaseMissing('audit_logs', ['action' => 'transaction.conflict']);
        $this->assertSame('02', $attempt->refresh()->raw_response['rc']);
    }

    public static function checks(): array
    {
        return [['poll', '54'], ['admin', '54'], ['poll', '00'], ['admin', '00']];
    }

    public static function boundaries(): iterable
    {
        foreach (self::checks() as [$path, $rc]) {
            foreach (['select', 'transport'] as $point) {
                yield "$path $rc $point" => [$path, $rc, $point];
            }
        }
    }

    #[DataProvider('boundaries')]
    public function test_callback_wins_before_transport(string $path, string $rc, string $point): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->atSecond($path === 'admin' ? 901 : 60);
        Queue::fake();
        if ($path === 'admin') {
            app(AdminTransactionService::class)->handle(User::factory()->create(['role' => 'admin']), $this->order, 'check', 'Periksa');
        } else {
            $this->processor->poll();
        }
        $job = Queue::pushed(ProcessTransaction::class)->sole();
        $paused = false;
        $pause = function () use (&$paused, $attempt, $rc) {
            if ($paused) {
                return;
            }
            $paused = true;
            $this->concurrentCallback($attempt->request, $rc);
            $this->assertSame($rc, $attempt->refresh()->raw_response['rc']);
            $this->outcome('pending', 1);
        };
        if ($point === 'select') {
            DB::listen(function ($query) use ($pause) {
                if (! DB::transactionLevel() && str_contains($query->sql, 'audit_logs')
                    && in_array('transaction.conflict', $query->bindings, true)) {
                    $pause();
                }
            });
        } else {
            Event::listen(RequestSending::class, $pause);
        }
        $job->handle($this->processor);
        $this->assertTrue($paused);
        $this->sendCallback($attempt->request, $rc);
        $job->handle($this->processor);
        $this->outcome($rc === '54' ? 'failed' : 'success', 1);
    }

    #[DataProvider('checks')]
    public function test_sender_holds_lock_until_upload_and_callback_commits_before_response(string $path, string $rc): void
    {
        Http::fake(['https://api.digiflazz.com/v1/transaction' => function (Request $request, array $options) use ($rc) {
            $this->assertSame(0, DB::transactionLevel());
            $attempt = $this->order->attempts()->sole();
            $this->posts[] = $request['ref_id'];
            if (count($this->posts) === 2) {
                $options['progress'](0, 0, 1, 0);
                if (DB::getDriverName() === 'mysql') {
                    $child = $this->supplierProcess($attempt->request, $rc);
                    $child->start();
                    $this->assertTrue($child->waitUntil(fn ($type, $data) => $type === Process::OUT && str_contains($data, "\n")));
                    $id = (int) $child->getOutput();
                    // Sesudah SELECT terakhir, amati callback benar-benar menunggu GET_LOCK.
                    $deadline = microtime(true) + 8;
                    do {
                        $waiting = DB::table('information_schema.processlist')->where('id', $id)
                            ->where('info', 'like', '%get_lock(%')->exists();
                        if (! $waiting) {
                            usleep(10000);
                        }
                    } while (! $waiting && $child->isRunning() && microtime(true) < $deadline);
                    $this->assertTrue($waiting, $child->getErrorOutput());
                }
                $this->assertSame('03', $attempt->refresh()->raw_response['rc']);
                $options['progress'](0, 0, 1, 1);
                if (isset($child)) {
                    $this->assertSame(0, $child->wait(), $child->getErrorOutput());
                } else {
                    $this->sendCallback($attempt->request, $rc);
                }
                $this->assertSame($rc, $attempt->refresh()->raw_response['rc']);
                $this->assertSame('pending', $this->order->refresh()->status);
            }

            return Http::response(['data' => [...$attempt->request, 'status' => 'Pending', 'rc' => '03']]);
        }]);
        $this->processor->process($this->order->id);
        $this->atSecond($path === 'admin' ? 901 : 60);
        if ($path === 'admin') {
            $this->adminCheck();
        } else {
            $this->processor->process($this->order->id);
        }
        $this->outcome($rc === '54' ? 'failed' : 'success', 2);
        $this->assertCount(1, array_unique($this->posts));
    }

    #[DataProvider('checks')]
    public function test_callback_after_selection_before_post(string $path, string $rc): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        $this->atSecond($path === 'admin' ? 901 : 60);
        Queue::fake();
        if ($path === 'admin') {
            app(AdminTransactionService::class)->handle(User::factory()->create(['role' => 'admin']), $this->order, 'check', 'Periksa');
        } else {
            $this->processor->poll();
        }
        $job = Queue::pushed(ProcessTransaction::class)->sole();
        $paused = false;
        Event::listen(TransactionCommitted::class, function () use (&$paused, $attempt, $rc) {
            if ($paused) {
                return;
            }
            $paused = true;
            $this->sendCallback($attempt->request, $rc);
        });
        $job->handle($this->processor);
        $this->assertTrue($paused);
        $job->handle($this->processor);
        $this->outcome($rc === '54' ? 'failed' : 'success', 1);
    }

    public function test_retry_keeps_acknowledgement_through_timeout_and_rejected_check(): void
    {
        $this->supplier(fn ($n, $request) => match ($n) {
            1 => [...$request, 'status' => 'Pending', 'rc' => '03'],
            2 => null,
            3 => [...$request, 'status' => 'Gagal', 'rc' => '43'],
            default => [...$request, 'status' => 'Sukses', 'rc' => '00', 'sn' => 'OK'],
        });
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        $this->atSecond(59);
        $this->processor->process($this->order->id);
        $this->outcome('pending', 1);
        $this->atSecond(60);
        $this->processor->process($this->order->id);
        $this->outcome('pending', 2);
        $this->assertSame('03', $attempt->refresh()->raw_response['rc'] ?? null);
        $this->atSecond(901);
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('pending', 3);
        $this->assertSame('03', $attempt->refresh()->raw_response['rc'] ?? null);
        $this->assertTrue($this->order->needs_review);
        $this->atSecond(960);
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('pending', 3);
        $this->atSecond(961);
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('success', 4);
        $this->assertSame([$attempt->supplier_ref_id], array_unique($this->posts));
    }

    private function adminCheck(): void
    {
        Queue::fake();
        app(AdminTransactionService::class)->handle(User::factory()->create(['role' => 'admin']), $this->order, 'check', 'Periksa');
        Queue::pushed(ProcessTransaction::class)->sole()->handle($this->processor);
    }

    #[TestWith(['54', true])]
    #[TestWith(['54', false])]
    #[TestWith(['02', true])]
    #[TestWith(['02', false])]
    #[TestWith(['00', true])]
    #[TestWith(['00', false])]
    public function test_final_callback_and_matching_check_rejection(string $rc, bool $callbackFirst): void
    {
        $this->supplier(function ($n, $request) use ($rc, $callbackFirst) {
            if ($n === 1) {
                return [...$request, 'status' => 'Pending', 'rc' => '03'];
            }
            if ($callbackFirst) {
                $this->sendCallback($request, $rc);
                $this->outcome('pending', 2);
            }

            return [...$request, 'status' => 'Gagal', 'rc' => '43'];
        });
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->atSecond(901);
        $this->adminCheck();
        if (! $callbackFirst) {
            $this->outcome('pending', 2);
            $this->assertSame('03', $attempt->refresh()->raw_response['rc']);
            $this->sendCallback($attempt->request, $rc);
        }
        $this->sendCallback($attempt->request, $rc);
        $this->processor->poll();
        $this->processor->poll();
        $this->processor->process($this->order->id, $attempt->id);
        $this->assertSame([$attempt->supplier_ref_id, $attempt->supplier_ref_id], $this->posts);
        $this->assertSame($rc, $attempt->refresh()->raw_response['rc']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'transaction.conflict']);
        $this->outcome($rc === '00' ? 'success' : 'failed', 2);
    }

    #[TestWith(['http400'])]
    #[TestWith(['customer_no'])]
    #[TestWith(['ref_id'])]
    #[TestWith(['buyer_sku_code'])]
    #[TestWith(['initial'])]
    #[TestWith(['opposite'])]
    #[TestWith(['callback'])]
    public function test_ambiguous_or_conflicting_response_after_final_stays_in_review(string $case): void
    {
        $this->supplier(function ($n, $request) use ($case) {
            if ($n === 1 && $case !== 'initial') {
                return [...$request, 'status' => 'Pending', 'rc' => '03'];
            }
            $this->sendCallback($request, '54');
            if ($case === 'callback') {
                $this->sendCallback($request, '43');

                return [...$request, 'status' => 'Pending', 'rc' => '03'];
            }

            return match ($case) {
                'http400' => ['rc' => '43'],
                'opposite' => [...$request, 'status' => 'Sukses', 'rc' => '00'],
                'initial' => [...$request, 'status' => 'Gagal', 'rc' => '43'],
                default => [...$request, $case => 'mismatch', 'status' => 'Gagal', 'rc' => '43'],
            };
        }, $case === 'http400' ? 400 : 200);
        $this->processor->process($this->order->id);
        $this->atSecond(901);
        if ($case !== 'initial') {
            $this->adminCheck();
        }
        $this->processor->poll();
        $this->outcome('pending', $case === 'initial' ? 1 : 2);
        $this->assertTrue($this->order->needs_review);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.conflict']);
    }

    private function pauseAfterSelection(int $until): void
    {
        $paused = false;
        Event::listen(TransactionCommitted::class, function () use (&$paused, $until) {
            if (! $paused && $this->order->refresh()->send_token !== null) {
                $paused = true;
                $this->atSecond($until);
            }
        });
    }

    public function test_unbacked_callback_preserves_evidence_without_finalizing(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        BalanceMutation::where('type', 'purchase')->delete();
        $this->sendCallback($attempt->request, '00');
        $this->assertSame('success', $attempt->refresh()->result);
        $this->assertSame('pending', $this->order->refresh()->status);
        $this->assertTrue($this->order->needs_review);
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertCount(1, $this->posts);
    }

    public function test_wallet_refund_retries_without_reposting_or_duplicating_webhook(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Gagal', 'rc' => '54']);
        $writes = 0;
        BalanceMutation::created(function (BalanceMutation $entry) use (&$writes) {
            if ($entry->type === 'refund' && ++$writes === 1) {
                throw new PDOException('Konflik saat refund', 40001);
            }
        });

        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $this->assertSame(2, $writes);
        $this->outcome('failed', 1);
        $this->assertSame([20000, 500, 20000], BalanceMutation::orderBy('id')->pluck('balance_after')->all());
    }

    private function fractionalTimeout(): TransactionAttempt
    {
        $base = now()->startOfMinute();
        $this->order->update(['created_at' => $base]);
        $this->travelTo($base);
        $this->supplier(function ($n, $request) use ($base) {
            if ($n === 1) {
                $this->assertSame('00.400000', now()->format('s.u'));
                $this->travelTo($base->copy()->addMilliseconds(550));

                return [...$request, 'status' => 'Gagal', 'rc' => '01'];
            }

            return [...$request, 'status' => 'Pending', 'rc' => '03'];
        });
        $this->travelTo($base->copy()->addMilliseconds(400));
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->assertTrue($attempt->updated_at->eq($base->copy()->addSecond()));
        $this->travelTo($base->copy()->addMilliseconds(800));

        return $attempt;
    }

    #[TestWith(['54'])]
    #[TestWith(['03'])]
    public function test_fractional_callback_retries_after_rollback(string $rc): void
    {
        $attempt = $this->fractionalTimeout();
        $this->assertSame(0, DB::transactionLevel());
        $updates = [];
        TransactionAttempt::updating(function (TransactionAttempt $model) use (&$updates) {
            $this->assertSame(1, DB::transactionLevel());
            $updates[] = $model;
            if (count($updates) === 1) {
                // SQLSTATE simulasi, rollback dan retry dijalankan oleh Laravel.
                throw new PDOException('Simulasi konflik transaksi', 40001);
            }
        });

        $rollbacks = 0;
        Event::listen(TransactionRolledBack::class, function () use (&$rollbacks, &$updates) {
            $rollbacks++;
            $this->assertTrue($updates[0]->timestamps);
        });

        $this->sendCallback($attempt->request, $rc);
        $this->assertSame(1, $rollbacks);
        $this->assertCount(2, $updates);
        $this->assertSame($updates[0], $updates[1]);
        $this->assertTrue($updates[1]->timestamps);
        $this->assertTrue($updates[1]->updated_at->eq($this->order->created_at->addSecond()));
        $this->assertSame($rc, $attempt->refresh()->raw_response['rc']);
        $this->outcome($rc === '54' ? 'failed' : 'pending', 1);

        $this->sendCallback($attempt->request, $rc);
        $this->assertTrue($attempt->refresh()->updated_at->eq($this->order->created_at->addSecond()));
        $this->assertSame($rc, $attempt->raw_response['rc']);
        $this->assertNull($this->order->refresh()->send_token);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'transaction.conflict']);
        $this->outcome($rc === '54' ? 'failed' : 'pending', 1);

        if ($rc === '03') {
            $this->travelTo($this->order->created_at->addMilliseconds(60100));
            $this->processor->process($this->order->id);
            $this->outcome('pending', 1);
            $this->atSecond(61);
            $this->processor->process($this->order->id);
            $this->outcome('pending', 2);
            $this->assertSame([$attempt->supplier_ref_id, $attempt->supplier_ref_id], $this->posts);
        }
    }

    #[TestWith(['poll'])]
    #[TestWith(['admin'])]
    public function test_fractional_callback_cannot_shorten_send_interval(string $path): void
    {
        $attempt = $this->fractionalTimeout();
        $base = $this->order->created_at;
        $this->sendCallback($attempt->request, '03');
        $this->sendCallback([...$attempt->request, 'message' => 'Ulang'], '03');
        $this->assertSame('Ulang', $attempt->refresh()->raw_response['message']);
        $this->assertTrue($attempt->updated_at->eq($base->copy()->addSecond()));
        $this->assertSame('03', $attempt->raw_response['rc']);
        $this->assertNull($this->order->refresh()->send_token);

        foreach ([60100, 61000] as $ms) {
            $this->travelTo($base->copy()->addMilliseconds($ms));
            if ($path === 'admin') {
                $this->adminCheck();
            } else {
                Queue::fake();
                $this->processor->poll();
                Queue::pushed(ProcessTransaction::class)->sole()->handle($this->processor);
            }
            $this->outcome('pending', $ms === 60100 ? 1 : 2);
        }
        $this->assertSame([$attempt->supplier_ref_id, $attempt->supplier_ref_id], $this->posts);
    }

    public function test_fractional_callback_keeps_overdue_admin_check_throttled(): void
    {
        $base = now()->startOfMinute();
        $this->order->update(['created_at' => $base]);
        $this->travelTo($base);
        $this->supplier(function ($n, $request) use ($base) {
            if ($n === 2) {
                $this->travelTo($base->copy()->addMilliseconds(901550));

                return [...$request, 'status' => 'Gagal', 'rc' => '01'];
            }

            return [...$request, 'status' => 'Pending', 'rc' => '03'];
        });
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->travelTo($base->copy()->addMilliseconds(901400));
        $this->adminCheck();
        $this->travelTo($base->copy()->addMilliseconds(901800));
        $this->sendCallback([...$attempt->request, 'message' => 'Ulang'], '03');
        $this->travelTo($base->copy()->addMilliseconds(961100));
        Queue::fake();
        app(AdminTransactionService::class)->handle(User::factory()->create(['role' => 'admin']), $this->order, 'check', 'Periksa');
        Queue::assertNotPushed(ProcessTransaction::class);
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('pending', 2);
        $this->atSecond(962);
        $this->adminCheck();
        $this->outcome('pending', 3);
        $this->assertCount(1, array_unique($this->posts));
    }

    #[TestWith(['43', '54', 'failed'])]
    #[TestWith(['43', '02', 'failed'])]
    #[TestWith(['43', '00', 'success'])]
    #[TestWith(['00', '54', 'pending'])]
    public function test_callback_between_check_response_and_sender_relock(string $response, string $callback, string $expected): void
    {
        $interrupted = false;
        $this->supplier(function ($n, $request) use ($response, $callback, &$interrupted) {
            if ($n === 1) {
                return [...$request, 'status' => 'Pending', 'rc' => '03'];
            }
            DB::connection()->beforeStartingTransaction(function () use ($request, $callback, &$interrupted) {
                if ($interrupted) {
                    return;
                }
                $interrupted = true;
                $this->concurrentCallback($request, $callback);
                $this->outcome('pending', 2);
                $this->assertNotNull($this->order->send_token);
            });

            return [...$request, 'status' => $response === '00' ? 'Sukses' : 'Gagal', 'rc' => $response];
        });
        $this->processor->process($this->order->id);
        $this->atSecond(901);
        $this->adminCheck();
        $this->assertTrue($interrupted);
        $this->processor->poll();
        $this->outcome($expected, 2);
        $this->assertCount(1, array_unique($this->posts));
        $this->assertNull($this->order->send_token);
        $this->assertSame($expected === 'pending', DB::table('audit_logs')->where('action', 'transaction.conflict')->exists());
    }

    public function test_delayed_post_timeout_preserves_ack_and_actual_interval(): void
    {
        $this->supplier(function ($n, $request) {
            if ($n === 2) {
                $this->assertTrue(now()->eq($this->order->created_at->addSeconds(65)));

                return null;
            }

            return [...$request, 'status' => 'Pending', 'rc' => '03'];
        });
        $this->processor->process($this->order->id);
        $this->atSecond(60);
        $this->pauseAfterSelection(65);
        $this->processor->process($this->order->id);
        $this->outcome('pending', 2);
        $this->assertSame('03', $this->order->attempts()->sole()->raw_response['rc']);
        foreach ([120, 124, 125] as $second) {
            $this->atSecond($second);
            $this->processor->process($this->order->id);
            $this->outcome('pending', $second === 125 ? 3 : 2);
        }
        $this->assertCount(1, array_unique($this->posts));
    }

    public function test_expired_before_first_post_recovers_unsent_order(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->atSecond(900);
        $this->pauseAfterSelection(901);
        $this->processor->process($this->order->id);
        $this->processor->poll();
        $this->processor->process($this->order->id);
        $this->outcome('failed', 0);
        $this->assertSame('unsent', $this->order->attempts()->sole()->result);
        $this->assertNull($this->order->send_token);
    }

    #[TestWith([900, 901])]
    #[TestWith([89 * 86400 - 1, 89 * 86400])]
    public function test_delayed_check_revalidates_age_before_http(int $selected, int $send): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $this->atSecond($selected);
        $this->pauseAfterSelection($send);
        $this->adminCheck();
        $this->assertTrue(now()->eq($this->order->created_at->addSeconds($send)));
        $this->outcome('pending', 1);
        $this->assertNull($this->order->send_token);
        $this->sendCallback($this->order->attempts()->sole()->request, '00');
        $this->outcome('success', 1);
    }

    public function test_rejection_alone_cannot_reverse_an_acknowledged_purchase(): void
    {
        $this->supplier(fn ($n, $request) => $n === 1
            ? [...$request, 'status' => 'Pending', 'rc' => '03']
            : [...$request, 'status' => 'Gagal', 'rc' => '43']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        $this->atSecond(901);
        $this->processor->process($this->order->id, $attempt->id);
        $this->processor->poll();
        $this->outcome('pending', 2);
        $this->sendCallback($attempt->request, '00');
        $this->outcome('success', 2);
    }

    public function test_changed_buyer_blocks_poll_and_admin(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        config(['h2h.username' => 'buyer-b']);
        $this->atSecond(60);
        $this->processor->process($this->order->id);
        $this->atSecond(901);
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('pending', 1);
        $this->assertTrue($this->order->needs_review);
    }

    public function test_age_limit_and_missing_evidence(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        $this->atSecond(89 * 86400 - 1);
        $this->assertNotNull($this->processor->confirmedPending($this->order->refresh()));
        $this->atSecond(89 * 86400);
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('pending', 1);
        $this->atSecond(901);
        $attempt->update(['raw_response' => ['status' => 'Pending', 'rc' => '03']]);
        $this->atSecond(962);
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('pending', 1);
    }

    public function test_conflicting_success_from_previous_seller_blocks_refund(): void
    {
        Product::where('sku', 'ML86')->firstOrFail()->sellers()->create([
            'buyer_sku_code' => 'BACKUP', 'priority' => 999, 'cost' => 18500,
        ]);
        $this->supplier(fn ($n, $request) => $n === 1
            ? [...$request, 'status' => 'Gagal', 'rc' => '02']
            : [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        [$first, $second] = $this->order->attempts()->oldest('id')->get();
        $this->sendCallback($first->request, '00');
        $this->sendCallback($second->request, '54');
        $this->atSecond(901);
        $this->processor->poll();
        $this->outcome('pending', 2);
        $this->assertTrue($this->order->needs_review);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.conflict']);
    }

    public function test_check_interrupted_before_upload_releases_the_lock(): void
    {
        $this->supplier(function ($n, $request) {
            if ($n > 1) {
                throw new \RuntimeException('transport stopped');
            }

            return [...$request, 'status' => 'Pending', 'rc' => '03'];
        }, upload: false);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->sole();
        $this->atSecond(60);
        if (DB::getDriverName() === 'mysql') {
            // exit di dalam handler melewati finally pengirim dan pelepasan kunci eksplisit.
            $sender = $this->supplierProcess($attempt->request, 'stop');
            $this->assertSame(88, $sender->run(), $sender->getErrorOutput());
            $this->outcome('pending', 1);
            $token = $this->order->send_token;
            $this->assertNotNull($token);
            $this->concurrentCallback($attempt->request, '54');
            $this->atSecond(901);
            $this->processor->process($this->order->id, $attempt->id);
            $this->outcome('pending', 1);
            $this->assertTrue($this->processor->settleStoppedSend($this->order->trx_id, $token));
            $this->outcome('failed', 1);
        } else {
            try {
                $this->processor->process($this->order->id);
                $this->fail('Transport tidak terputus');
            } catch (\RuntimeException $e) {
                $this->assertSame('transport stopped', $e->getMessage());
            }
            $this->outcome('pending', 2);
            $this->sendCallback($attempt->request, '54');
            $this->outcome('failed', 2);
        }
    }

    public static function interruptions(): array
    {
        return [['before', '54', false], ['before', '00', true], ['after', '02', true], ['after', '00', false]];
    }

    #[DataProvider('interruptions')]
    public function test_stopped_sender_needs_final_evidence_and_operator_confirmation(string $when, string $rc, bool $stored): void
    {
        $this->supplier(function ($n, $request) use ($stored, $rc) {
            if ($n === 2 && $stored) {
                $this->sendCallback($request, $rc);
            }

            return [...$request, 'status' => 'Pending', 'rc' => '03'];
        });
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        $this->atSecond(60);
        $armed = true;
        if ($when === 'before') {
            Event::listen(TransactionCommitted::class, function () use (&$armed, $attempt, $stored, $rc) {
                if ($armed) {
                    $armed = false;
                    if ($stored) {
                        $this->sendCallback($attempt->request, $rc);
                    }
                    throw new \RuntimeException('worker stopped');
                }
            });
        } else {
            Transaction::updating(function (Transaction $order) use (&$armed) {
                if ($armed && $order->isDirty('send_token') && $order->send_token === null) {
                    $armed = false;
                    throw new \RuntimeException('worker stopped');
                }
            });
        }
        try {
            $this->processor->process($this->order->id);
            $this->fail('Worker tidak terputus');
        } catch (\RuntimeException $exception) {
            $this->assertSame('worker stopped', $exception->getMessage());
        }
        $posts = $when === 'before' ? 1 : 2;
        $this->outcome('pending', $posts);
        $args = ['trx_id' => $this->order->trx_id, 'token' => $this->order->send_token];
        $confirmed = [...$args, '--sender-stopped' => true];
        $this->assertNotNull($args['token']);
        $this->atSecond(901);
        $this->processor->poll();
        $this->processor->process($this->order->id, $attempt->id);
        $this->outcome('pending', $posts);
        if (! $stored) {
            $this->artisan('h2h:settle-stopped', $confirmed)->assertFailed();
            $this->sendCallback($attempt->request, $rc);
        }
        $this->artisan('h2h:settle-stopped', $args)->assertFailed();
        $this->artisan('h2h:settle-stopped', [...$confirmed, 'token' => 'stale'])->assertFailed();
        $this->outcome('pending', $posts);
        Queue::fake();
        $this->artisan('h2h:settle-stopped', $confirmed)->assertSuccessful();
        $this->artisan('h2h:settle-stopped', $confirmed)->assertFailed();
        $this->sendCallback($attempt->request, $rc);
        $this->processor->poll();
        $this->outcome($rc === '00' ? 'success' : 'failed', $posts);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.sender_stopped']);
        Queue::assertNotPushed(ProcessTransaction::class);
    }

    public function test_final_callback_during_http_waits_for_sender_even_past_deadline(): void
    {
        $this->supplier(function ($n, $request) {
            $this->sendCallback($request, '54');
            $this->atSecond(901);
            $this->processor->poll();
            $this->processor->process($this->order->id);
            $this->outcome('pending', 1);

            return null;
        });
        $this->processor->process($this->order->id);
        $this->outcome('failed', 1);
    }

    #[TestWith(['01'])]
    #[TestWith(['70'])]
    public function test_matching_supplier_timeout_is_not_a_conflicting_final(string $rc): void
    {
        $this->supplier(function ($n, $request) use ($rc) {
            $this->sendCallback($request, '02');

            return [...$request, 'status' => 'Gagal', 'rc' => $rc];
        });
        $this->processor->process($this->order->id);
        $this->atSecond(901);
        $this->processor->poll();
        $this->outcome('failed', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'transaction.conflict']);
    }

    public function test_opposite_final_during_send_stays_in_review(): void
    {
        $this->supplier(function ($n, $request) {
            $this->sendCallback($request, '02');

            return [...$request, 'status' => 'Sukses', 'rc' => '00'];
        });
        $this->processor->process($this->order->id);
        $this->atSecond(901);
        $this->processor->poll();
        $this->outcome('pending', 1);
        $this->assertTrue($this->order->needs_review);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.conflict']);
    }

    public function test_legacy_conflict_or_incomplete_failure_never_auto_refunds(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Gagal', 'rc' => '02']);
        $this->processor->process($this->order->id);
        $attempt = $this->order->attempts()->firstOrFail();
        $raw = $attempt->raw_response;
        $attempt->update(['raw_response' => ['status' => 'Gagal', 'rc' => '02']]);
        $this->processor->process($this->order->id);
        $this->outcome('pending', 1);
        $attempt->update(['raw_response' => $raw]);
        DB::table('audit_logs')->insert([
            'action' => 'transaction.conflict', 'subject_type' => 'transaction', 'subject_id' => $this->order->id,
            'after' => json_encode(['attempt' => $attempt->id, 'rejected' => 'pending']), 'created_at' => now(),
        ]);
        $this->atSecond(901);
        $this->processor->poll();
        $this->outcome('pending', 1);
        $this->assertTrue($this->order->needs_review);
    }

    public function test_initial_rejection_is_distinct_from_rejected_check(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Gagal', 'rc' => '43']);
        $this->processor->process($this->order->id);
        $this->processor->process($this->order->id);
        $this->outcome('failed', 1);
    }

    public function test_legacy_attempt_without_buyer_identity_is_not_replayed(): void
    {
        $this->supplier(fn ($n, $request) => [...$request, 'status' => 'Pending', 'rc' => '03']);
        $this->processor->process($this->order->id);
        $this->order->update(['buyer_hash' => null]);
        $this->atSecond(60);
        $this->processor->process($this->order->id);
        $this->atSecond(901);
        $this->processor->process($this->order->id, $this->order->attempts()->firstOrFail()->id);
        $this->outcome('pending', 1);
        $this->assertTrue($this->order->needs_review);
    }
}
