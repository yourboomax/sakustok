<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CredentialService;
use App\Services\TransactionProcessor;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DigiflazzBoundaryTest extends TestCase
{
    use DatabaseMigrations;

    private Transaction $order;

    private TransactionProcessor $processor;

    private int $posts = 0;

    public function runDatabaseMigrations(): void
    {
        // Seperti trait, tanpa migrate:rollback: down() menolak menghapus bukti, dan basis data
        // :memory: hilang bersama aplikasinya.
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
    }

    protected function beforeRefreshingDatabase(): void
    {
        config([
            'database.default' => 'boundary',
            'database.connections.boundary' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'queue.default' => 'sync',
            'queue.connections.database.connection' => 'boundary',
            'queue.connections.database.table' => 'jobs',
        ]);
        $this->assertSame('', DB::getPdo()->query('pragma database_list')->fetchColumn(2));
    }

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

    private function sendCallback(array $request, string $rc = '00'): void
    {
        $body = json_encode(['data' => [...$request, 'status' => $rc === '00' ? 'Sukses' : 'Gagal', 'rc' => $rc, 'sn' => 'OK']]);
        $this->call('POST', '/api/callbacks/digiflazz', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $body, 'test-only'),
        ], $body)->assertOk();
    }

    private function outcome(string $status, int $posts): void
    {
        $this->assertSame([
            $status, $posts, 1, (int) ($status === 'failed'), (int) ($status !== 'pending'),
            $status === 'failed' ? 20000 : 500,
        ], [
            $this->order->refresh()->status, $this->posts, BalanceMutation::where('type', 'purchase')->count(),
            BalanceMutation::where('type', 'refund')->count(), DB::table('webhook_deliveries')->count(), Balance::sole()->amount,
        ], 'status, POST, debit, refund, webhook, saldo');
    }

    #[TestWith(['before'])]
    #[TestWith(['during'])]
    #[TestWith(['none'])]
    public function test_late_success_from_first_seller_at_backup_boundary(string $callback): void
    {
        Product::where('sku', 'ML86')->sole()->sellers()->create([
            'buyer_sku_code' => 'BACKUP', 'priority' => 999, 'cost' => 18500,
        ]);
        Http::fake(function ($request, $options) use ($callback) {
            $this->assertSame(0, DB::transactionLevel());
            $attempt = $this->order->attempts()->latest('id')->firstOrFail();
            $this->posts++;
            $this->assertSame($attempt->supplier_ref_id, $request['ref_id']);
            $options['progress'](0, 0, 1, 1);
            if ($this->posts === 2 && $callback === 'during') {
                $this->sendCallback($this->order->attempts()->oldest('id')->firstOrFail()->request);
            }

            return Http::response(['data' => [...$attempt->request, 'status' => 'Gagal', 'rc' => $this->posts === 1 ? '02' : '54']]);
        });
        $this->processor->process($this->order->id);
        $first = $this->order->attempts()->sole();
        if ($callback === 'before') {
            Event::listen(RequestSending::class, fn () => $this->sendCallback($first->request));
        }
        $this->processor->process($this->order->id);
        $this->atSecond(901);
        $this->processor->poll();
        if ($callback === 'none') {
            $this->outcome('failed', 2);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'transaction.conflict']);

            return;
        }
        $this->outcome('pending', $callback === 'before' ? 1 : 2);
        $this->assertTrue($this->order->needs_review);
        $this->assertDatabaseHas('audit_logs', ['action' => 'transaction.conflict']);
        $this->assertSame('02', $first->refresh()->raw_response['rc']);
        $backup = $this->order->attempts()->latest('id')->firstOrFail();
        $this->assertSame('BACKUP', $backup->request['buyer_sku_code']);
        $this->assertSame($callback === 'during' ? '54' : null, $backup->raw_response['rc'] ?? null);
    }
}
