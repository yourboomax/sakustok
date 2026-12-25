<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LedgerInspectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->seed();
        $user = User::factory()->create();
        $deposit = $this->makeDeposit(['user_id' => $user->id, 'merchant_ref' => 'PRIVATE-DEP',
            'status' => 'paid', 'paid_at' => now(), 'amount' => 50000]);
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($user->id, $deposit->id, $deposit->amount);
        $order = app(TransactionService::class)->create($user, [
            'sku' => 'FF70', 'destination' => '00998877', 'ref_id' => 'PRIVATE-ORDER',
        ]);
        $this->assertTrue($this->failAndRefund($order));
        $this->approvedAdjust(User::factory()->create(['role' => 'admin']), $user, -100, 'PRIVATE-ADJUSTMENT');
        Queue::fake();
    }

    public function test_check_is_read_only_and_does_not_disclose_references_or_initialize_mode(): void
    {
        DB::table('settings')->where('key', 'trading_mode')->delete();
        DB::enableQueryLog();
        $this->assertSame(0, Artisan::call('h2h:check-ledger'));
        foreach (DB::getQueryLog() as $query) {
            $this->assertMatchesRegularExpression('/^\s*(select|with)\b/i', $query['query']);
        }
        $this->assertStringNotContainsString('PRIVATE-', Artisan::output());
        $this->assertDatabaseMissing('settings', ['key' => 'trading_mode']);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_late_unpaid_reviews_and_pending_debits_do_not_require_a_credit_or_refund(): void
    {
        $id = DB::table('transactions')->value('user_id');
        $this->makeDeposit(['user_id' => $id, 'merchant_ref' => 'LATE', 'status' => 'expired', 'needs_review' => true]);
        app(TransactionService::class)->create(User::findOrFail($id), [
            'sku' => 'FF70', 'destination' => '00998877', 'ref_id' => 'PENDING',
        ]);
        $this->assertSame(0, Artisan::call('h2h:check-ledger'));
        $this->assertDatabaseCount('balance_mutations', 5);
    }

    public static function corruptions(): array
    {
        return [
            ['running', 'saldo_berjalan'], ['cache', 'saldo_cache'], ['orphan', 'referensi'],
            ['paid', 'referensi'], ['wrong-account', 'referensi'], ['amount', 'referensi'],
            ['missing-refund', 'referensi'], ['extra-refund', 'referensi'], ['sandbox', 'referensi'],
            ['note', 'koreksi'], ['audit', 'koreksi'], ['missing-audit', 'koreksi'], ['missing-entry', 'koreksi'],
        ];
    }

    #[DataProvider('corruptions')]
    public function test_detects_ledger_discrepancies_without_repair(string $case, string $label): void
    {
        $entry = fn ($type) => DB::table('balance_mutations')->where('type', $type);
        $audit = DB::table('audit_logs')->where('action', 'balance.adjusted');
        // Simulasi kerusakan historis pada fixture terisolasi sebelum jurnal disegel.
        $guards = require database_path('migrations/2026_12_27_000002_seal_financial_journals.php');
        $guards->down();
        match ($case) {
            'running' => $entry('purchase')->update(['balance_after' => 1]),
            'cache' => DB::table('balances')->update(['amount' => 0]),
            'orphan' => $entry('deposit')->update(['reference_id' => 999]),
            'paid' => DB::table('deposits')->update(['status' => 'expired']),
            'wrong-account' => DB::table('transactions')->update(['user_id' => User::factory()->create()->id]),
            'amount' => DB::table('transactions')->update(['price' => 500]),
            'missing-refund' => $entry('refund')->delete(),
            'extra-refund' => DB::table('transactions')->update(['status' => 'success']),
            'sandbox' => DB::table('transactions')->update(['mode' => 'sandbox']),
            'note' => $entry('adjustment')->update(['note' => ' ']),
            'audit' => $audit->update(['after' => json_encode(['amount' => 100, 'reason' => 'PRIVATE-ADJUSTMENT'])]),
            'missing-audit' => $audit->delete(),
            'missing-entry' => $entry('adjustment')->delete(),
        };
        $guards->up();
        $before = DB::table('balance_mutations')->orderBy('id')->get()->toJson();
        $this->assertSame(1, Artisan::call('h2h:check-ledger'));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/'.$label.'=[1-9]/', $output);
        $this->assertStringNotContainsString('PRIVATE-', $output);
        $this->assertSame($before, DB::table('balance_mutations')->orderBy('id')->get()->toJson());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
