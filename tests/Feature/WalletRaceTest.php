<?php

namespace Tests\Feature;

use App\Jobs\ProcessTransaction;
use App\Models\BalanceMutation;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminOperations;
use App\Services\CredentialService;
use App\Services\LedgerInspection;
use App\Services\MemberNetwork;
use App\Services\SecurityPin;
use App\Services\TradingMode;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\RaceTestCase;

class WalletRaceTest extends RaceTestCase
{
    public function test_concurrent_initialization_and_conditional_debit(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        $this->assertSame('InnoDB', DB::selectOne("select engine as engine from information_schema.tables where table_schema = database() and table_name = 'balances'")->engine);
        TradingMode::guard();
        $user = User::factory()->create();
        $wallet = app(WalletService::class);
        $this->raceWallet($user->id, 'credit', 0, 'ok', fn () => $wallet->creditDeposit($user->id, 1, 13000));
        $this->assertSame(20000, $wallet->amount($user->id));

        $product = Product::create(['sku' => 'W1', 'name' => 'Uji', 'brand' => 'Uji', 'environment' => 'mock', 'status' => 'active']);
        $orders = [];
        foreach ([1, 2] as $id) {
            $orders[] = Transaction::create([
                'trx_id' => 'TEST'.$id, 'ref_id' => 'REF'.$id, 'user_id' => $user->id,
                'sku' => 'W1', 'environment' => 'mock', 'max_cost' => 11000,
                'product_id' => $product->id, 'destination' => '08123456789',
                'price' => 12000, 'cost' => 11000, 'status' => 'pending',
                'channel' => 'panel', 'mode' => 'production',
            ]);
        }
        $this->raceWallet($user->id, $orders[1]->id, 20000, '20', fn () => $wallet->purchase($orders[0]));
        $this->assertTrue($this->failAndRefund($orders[0]));
        // Refund kedua berhenti pada status. Debit kedua berhenti pada kunci unik mutasi.
        $this->assertFalse($this->failAndRefund($orders[0]));
        try {
            $wallet->purchase($orders[0]);
            $this->fail('Mutasi ganda diterima.');
        } catch (UniqueConstraintViolationException) {
        }
        $this->assertSame(20000, $wallet->amount($user->id));
        $entries = BalanceMutation::orderBy('id')->get();
        $this->assertSame([13000, 7000, -12000, 12000], $entries->pluck('amount')->all());
        $this->assertSame([13000, 20000, 8000, 20000], $entries->pluck('balance_after')->all());
        $this->assertSame($wallet->amount($user->id), $entries->sum('amount'));
    }

    public function test_same_reference_from_panel_and_api_debits_once(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        Queue::fake();
        $this->seed();
        $user = User::factory()->create();
        app(WalletService::class)->creditDeposit($user->id, 1, 20000);
        $input = ['ref_id' => 'SAME-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001', 'max_price' => 19500];
        $this->raceWallet($user->id, $input, 20000, 'SAME-1',
            fn () => app(TransactionService::class)->create($user, $input, 'production', 'panel'));
        $this->assertSame('panel', Transaction::sole()->channel);
        $this->assertSame([20000, 500], BalanceMutation::orderBy('id')->pluck('balance_after')->all());
        Queue::assertPushed(ProcessTransaction::class, 1);
    }

    public function test_adjustment_waits_for_admin_access_changes_before_writing_an_audit_or_credit(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        TradingMode::guard();
        $member = User::factory()->create();
        foreach ([['status' => 'frozen'], ['role' => 'member'], ['email_verified_at' => null]] as $change) {
            $admin = User::factory()->create(['role' => 'admin']);
            $approval = $this->propose(User::factory()->create(['role' => 'admin']),
                'balance.adjust', $member->id, ['amount' => 1000], 'Koreksi uji');
            $this->raceWallet($member->id, ['adjust' => $admin->id, 'approval' => $approval, 'otp' => $this->otp($admin)], 0, '13',
                fn () => $admin->forceFill($change)->save());
            $this->assertDatabaseCount('balance_mutations', 0);
            $this->assertDatabaseCount('balances', 0);
            $this->assertDatabaseMissing('audit_logs', ['action' => 'balance.adjusted']);
            $this->assertDatabaseHas('approval_requests', ['id' => $approval, 'status' => 'pending', 'approver_id' => null]);
            $this->reject(User::factory()->create(['role' => 'admin']), $approval);
        }
    }

    public function test_order_started_during_admin_freeze_rechecks_account_before_debit(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        $this->seed();
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($member->id, 1, 20000);
        $this->raceWallet($member->id, 'freeze', 20000, '13', fn () => app(AdminOperations::class)
            ->member($admin, $member, ['action' => 'freeze', 'reason' => 'Tinjauan akun']));
        $this->assertTrue($member->fresh()->isFrozen());
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertSame(20000, $wallet->amount($member->id));
    }

    public function test_order_reserves_only_the_current_offer_after_a_concurrent_admin_change(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        $this->seed();
        $user = User::factory()->create();
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($user->id, 1, 20000);
        $product = Product::where('sku', 'ML86')->sole();
        $input = ['ref_id' => 'QUOTE-1', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001', 'max_price' => 19500];
        foreach ([
            ['panel', '22', fn () => $product->price()->update(['price' => 19600])],
            ['panel', '22', fn () => $product->price()->update(['price' => 19400, 'min_margin' => 400])],
            ['api', '22', fn () => $product->price()->update(['price' => 19600])],
            ['panel', '22', fn () => $product->update(['status' => 'disturbed'])],
            ['api', '22', fn () => $product->update(['status' => 'inactive'])],
            ['panel', '22', fn () => $product->sellers()->update(['is_blocked' => true])],
            ['api', '22', fn () => $product->sellers()->update(['cost' => 19001])],
            ['panel', '22', fn () => $product->price()->update(['min_margin' => 501])],
            ['api', '23', fn () => $product->update(['needs_zone' => false])],
            ['panel', '21', fn () => $product->delete()],
            ['api', '13', fn () => $user->forceFill(['email_verified_at' => null])->save()],
        ] as [$channel, $expected, $change]) {
            $this->raceWallet($user->id, compact('channel', 'input'), 20000, $expected, $change);
            $this->assertDatabaseCount('transactions', 0);
            $this->assertDatabaseCount('balance_mutations', 1);
            $this->assertSame(20000, $wallet->amount($user->id));
            if ($product->trashed()) {
                $product->restore();
            }
            $product->update(['status' => 'active', 'needs_zone' => true]);
            $product->price()->update(['price' => 19500, 'min_margin' => 500]);
            $product->sellers()->update(['cost' => 19000, 'is_blocked' => false]);
        }

        $user->forceFill(['email_verified_at' => now()])->save();
        $channel = 'api';
        $this->raceWallet($user->id, compact('channel', 'input'), 20000, 'price:19400', function () use ($product) {
            $product->price()->update(['price' => 19400]);
            $product->sellers()->update(['cost' => 18900]);
        });
        $product->update(['status' => 'disturbed']);
        $retry = app(TransactionService::class)->create($user, $input, 'production', 'panel');
        $this->assertSame(Transaction::sole()->id, $retry->id);
        $this->assertSame(19400, $retry->price);
        $this->assertSame(18900, $retry->max_cost);
        $this->assertSame([20000, -19400], BalanceMutation::orderBy('id')->pluck('amount')->all());
    }

    public function test_api_reservation_rechecks_access_after_concurrent_revocation_rotation_or_ip_change(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        $this->seed();
        $member = User::factory()->create();
        $service = app(CredentialService::class);
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($member->id, 1, 20000);
        foreach ([
            ['13', fn () => $service->revoke($member, 'production')],
            ['13', fn () => $service->issue($member, 'production', ['127.0.0.1'], null)],
            ['12', fn () => DB::table('api_credentials')->where('user_id', $member->id)->update(['ip_whitelist' => '[]'])],
            ['13', fn () => User::whereKey($member->id)->update(['role' => 'admin'])],
        ] as [$expected, $change]) {
            $access = $service->issue($member, 'production', ['127.0.0.1'], null);
            $this->raceWallet($member->id, compact('access'), 20000, $expected,
                fn () => User::whereKey($member->id)->lockForUpdate()->firstOrFail(), $change);
            $this->assertDatabaseCount('transactions', 0);
            $this->assertDatabaseCount('balance_mutations', 1);
            $this->assertSame(20000, $wallet->amount($member->id));
        }
    }

    public function test_partner_sends_and_voucher_redeem_races_preserve_one_settlement(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        config(['h2h.member_transfers' => true]);
        $wallet = app(WalletService::class);
        $network = app(MemberNetwork::class);
        $source = User::factory()->create(['role' => 'member']);
        $target = User::factory()->create(['role' => 'member']);
        $network->setAccess(User::factory()->create(['role' => 'admin']), $source, true, 'Pengujian transfer paralel');
        $network->join($target, $source->refresh()->partner_code, $source->id);
        app(SecurityPin::class)->set($source, ['current_password' => 'password', 'pin' => '150029']);
        $deposit = $this->makeDeposit(['user_id' => $source->id, 'merchant_ref' => 'NETWORK',
            'status' => 'paid', 'paid_at' => now(), 'amount' => 90000]);
        $wallet->creditDeposit($source->id, $deposit->id, 90000);
        $prepare = fn ($kind, $amount) => $wallet->reviewTransfer($source, $target->id, $kind, $amount,
            (string) Str::uuid())['review'];
        $send = fn ($review) => $wallet->confirmTransfer($source, $review, '150029');

        $first = $prepare('transfer', 20000);
        $this->raceWallet($source->id, ['review' => $first], 90000, 'duplicate', fn () => $send($first));
        $second = $prepare('transfer', 40000);
        $third = $prepare('transfer', 40000);
        $this->raceWallet($source->id, ['review' => $third], 70000, '20', fn () => $send($second));

        $held = $send($prepare('voucher', 15000));
        $this->raceWallet($target->id, ['redeem' => $held['code']], 60000, '23',
            fn () => $wallet->cancelVoucher($source, $held['transfer']->id));
        $paid = $send($prepare('voucher', 15000));
        $this->raceWallet($target->id, ['redeem' => $paid['code']], 60000, 'paid',
            fn () => $wallet->redeemVoucher($target, $paid['code']));
        $this->assertSame(15000, $wallet->amount($source->id));
        $this->assertSame(75000, $wallet->amount($target->id));
        $this->assertDatabaseCount('member_transfers', 4);
        $this->assertDatabaseCount('balance_mutations', 9);
        $this->assertSame(0, array_sum(app(LedgerInspection::class)->counts()));
    }

    private function raceWallet(int $user, string|int|array $operation, int $snapshot, string $expected, callable $first, ?callable $afterRead = null): void
    {
        $child = new Process([PHP_BINARY, base_path('tests/wallet-process.php')], base_path(), ['APP_ENV' => 'testing']);
        $child->setInput(json_encode([$this->race->target(), $user, $operation])."\n")->setTimeout(20);
        try {
            DB::transaction(function () use ($child, $first, $snapshot, $afterRead) {
                $first();
                $child->start();
                $this->assertTrue($child->waitUntil(fn () => str_contains($child->getOutput(), "\n")), $child->getErrorOutput());
                [$connection, $seen] = json_decode($child->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertNotSame((int) DB::selectOne('select connection_id() as id')->id, (int) $connection);
                $this->assertSame($snapshot, $seen);
                if ($afterRead) {
                    $afterRead();
                }
            });
            $this->assertSame(0, $child->wait(), $child->getErrorOutput());
            $this->assertSame($expected, explode("\n", $child->getOutput())[1]);
        } finally {
            $child->stop();
        }
    }
}
