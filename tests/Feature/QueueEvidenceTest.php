<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Services\Deposits\DepositService;
use App\Services\ServiceReadiness;
use App\Services\TransactionProcessor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QueueEvidenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['queue.default' => 'database', 'queue.failed.database' => DB::getDefaultConnection()]);
        $this->freezeTime();
    }

    private function state(string $name): string
    {
        $report = app(ServiceReadiness::class)->report();
        $rows = array_merge($report['Pembelian']['checks'], $report['Deposit']['checks']);

        return collect($rows)->firstWhere('name', $name)['state'];
    }

    public function test_skipped_middleware_and_unrelated_jobs_do_not_prove_the_order_handler_ran(): void
    {
        $job = $this->createMock(Job::class);
        $job->method('getQueue')->willReturn('transactions');
        event(new JobProcessed('database', $job));
        $this->assertNull(cache('operations.handler.transactions'));

        $processor = $this->mock(TransactionProcessor::class);
        $processor->shouldReceive('process')->twice()->with(123, null);
        $processor->shouldReceive('failoverReady')->with(123)->andReturnNull();
        $task = new ProcessTransaction(123);
        $lock = Cache::lock(ProcessTransaction::lockKey(123), ProcessTransaction::LOCK_SECONDS);
        $this->assertTrue($lock->get());
        $worker = app('queue.worker');
        try {
            Queue::pushOn('transactions', $task);
            $worker->runNextJob('database', 'transactions', new WorkerOptions());
            $this->assertDatabaseCount('jobs', 0);
            $this->assertNull(cache('operations.handler.transactions'));
        } finally {
            $lock->release();
        }
        foreach (['transactions', 'poller'] as $queue) {
            Queue::pushOn($queue, new ProcessTransaction(123));
            $worker->runNextJob('database', $queue, new WorkerOptions());
            $this->assertSame(now()->timestamp, cache('operations.handler.'.$queue));
            $this->assertSame('Siap', $this->state('Antrean '.$queue));
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        Http::assertNothingSent();
    }

    public function test_scheduler_records_poll_and_expiry_only_after_success(): void
    {
        app(Kernel::class)->all();
        $events = collect(app(Schedule::class)->events());
        foreach (['poll' => TransactionProcessor::class, 'expire' => DepositService::class] as $name => $service) {
            $task = $events->firstWhere('description', 'h2h:'.$name);
            $this->assertSame('* * * * *', $task->expression);
            $this->assertTrue($task->withoutOverlapping);
            $this->mock($service)->shouldReceive($name)->once()->andReturnNull();
            $task->run(app());
            $this->assertSame(now()->timestamp, cache('operations.'.$name));
            cache()->forget('operations.'.$name);
            $this->mock($service)->shouldReceive($name)->once()->andThrow(new \RuntimeException('Uji tugas gagal'));
            try {
                $task->run(app());
                $this->fail('Tugas seharusnya gagal.');
            } catch (\RuntimeException $error) {
                $this->assertSame('Uji tugas gagal', $error->getMessage());
            }
            $this->assertNull(cache('operations.'.$name));
        }
        Http::assertNothingSent();
    }

    public function test_bad_worker_and_scheduler_evidence_is_never_ready_and_does_not_break_the_report(): void
    {
        foreach (['now', 'invalid', [], true, now()->addMinute()->timestamp, now()->subMinutes(31)->timestamp] as $time) {
            foreach (['handler.transactions', 'handler.poller', 'poll', 'expire'] as $name) {
                cache()->put('operations.'.$name, $time);
            }
            foreach (['Antrean transactions', 'Antrean poller', 'Jadwal pemeriksaan status', 'Jadwal kedaluwarsa'] as $name) {
                $this->assertSame('Belum terverifikasi', $this->state($name));
            }
        }
    }

    public function test_database_queue_backlog_and_failures_override_recent_handler_evidence(): void
    {
        cache()->put('operations.handler.transactions', now()->timestamp);
        $this->assertSame('Siap', $this->state('Antrean transactions'));
        Queue::pushOn('transactions', new ProcessTransaction(123));
        DB::table('jobs')->update(['available_at' => now()->subMinutes(11)->timestamp]);
        $this->assertSame('Terhambat', $this->state('Antrean transactions'));
        DB::table('jobs')->delete();
        DB::table('failed_jobs')->insert([
            'uuid' => 'test', 'connection' => 'database', 'queue' => 'transactions',
            'failed_at' => now(), 'payload' => '{}', 'exception' => 'simulasi',
        ]);
        $this->assertSame('Terhambat', $this->state('Antrean transactions'));
        DB::table('failed_jobs')->delete();
        config(['queue.connections.database.table' => 'alternate_jobs']);
        $this->assertSame('Belum terverifikasi', $this->state('Antrean transactions'));
        config(['queue.connections.database.table' => 'jobs']);
        config(['queue.failed.driver' => 'null']);
        $this->assertSame('Belum terverifikasi', $this->state('Antrean transactions'));
    }
}
