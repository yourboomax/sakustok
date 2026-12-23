<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositActivationService;
use App\Services\Deposits\DepositMethods;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayDriver;
use App\Services\H2hException;
use App\Services\TradingMode;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\RaceTestCase;

class TripayRaceTest extends RaceTestCase
{
    public function test_reservation_rechecks_the_switch_method_and_account_after_waiting(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        $settings = ['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.tripay.live' => true,
            'h2h.tripay.key' => 'fake', 'h2h.tripay.private_key' => 'fake-secret', 'h2h.tripay.merchant' => 'test'];
        config($settings);
        TradingMode::guard();
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();
        foreach (['switch' => '99', 'method' => '23', 'freeze' => '13'] as $change => $reason) {
            $this->activateDeposits();
            $this->assertTrue(TradingMode::depositsEnabled());
            $child = new Process([PHP_BINARY, base_path('tests/tripay-process.php')], base_path(), ['APP_ENV' => 'testing']);
            $child->setInput(json_encode([$this->race->target(), $settings, $user->id, 'create'])."\n")->setTimeout(30);
            try {
                DB::transaction(function () use ($child, $user, $admin, $change) {
                    User::lockForUpdate()->findOrFail($user->id);
                    $child->start();
                    $this->assertTrue($child->waitUntil(fn () => str_contains($child->getOutput(), "\n")), $child->getErrorOutput());
                    $this->assertNotSame((int) DB::selectOne('select connection_id() as id')->id, (int) $child->getOutput());
                    match ($change) {
                        'switch' => app(DepositActivationService::class)->set($admin, false, 'Jeda uji'),
                        'method' => app(DepositMethods::class)->update($admin, ['QRIS' => 'off', 'BRIVA' => 'on', 'BNIVA' => 'on']),
                        'freeze' => User::whereKey($user->id)->update(['status' => 'frozen']),
                    };
                });
                $this->assertSame(0, $child->wait(), $child->getErrorOutput());
                $this->assertSame($reason, explode("\n", $child->getOutput())[1]);
                $this->assertDatabaseCount('deposits', 0);
                $this->assertDatabaseCount('balance_mutations', 0);
                app(DepositMethods::class)->update($admin, array_fill_keys(array_keys(DepositMethods::configured()), 'on'));
            } finally {
                $child->stop();
            }
        }

        // Simulasikan kegagalan setelah reservasi. Jangan kirim ulang atau membebaskan kuota.
        User::whereKey($user->id)->update(['status' => 'active']);
        config(['h2h.tripay.max_active_invoices' => 1]);
        Http::preventStrayRequests();
        Http::fake(function () {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseCount('deposits', 1);

            return Http::response([], 503);
        });
        foreach (['99', '29'] as $expected) {
            try {
                app(DepositService::class)->create($user, ['method' => 'QRIS', 'amount' => 50000]);
                $this->fail('Pembuatan seharusnya ditolak.');
            } catch (H2hException $e) {
                $this->assertSame($expected, $e->reason);
            }
        }
        $this->assertTrue(Deposit::sole()->needs_review);
        Http::assertSentCount(1);
    }

    public function test_reader_observes_unpaid_while_callback_is_committing(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        Http::preventStrayRequests();
        $settings = ['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'test',
            'h2h.key' => 'test', 'h2h.callback_secret' => 'test', 'h2h.tripay.live' => true,
            'h2h.tripay.key' => 'fake', 'h2h.tripay.private_key' => 'fake-secret',
            'h2h.tripay.merchant' => 'test', 'h2h.tripay.reconcile' => true];
        config($settings);
        TradingMode::guard();
        $user = User::factory()->create();
        $row = Deposit::create(['user_id' => $user->id, 'merchant_ref' => 'DEP1', 'gateway_ref' => 'T1',
            'method' => 'QRIS', 'environment' => 'live', 'status' => 'unpaid', 'amount' => 50000,
            'fee' => 500, 'expired_at' => now()->addHour(), 'created_at' => now()->subMinutes(10)]);
        $row->update(['invoice_mac' => app(TripayDriver::class)->invoiceMac($row)]);
        $paid = now()->timestamp;
        $child = new Process([PHP_BINARY, base_path('tests/tripay-process.php')], base_path(), ['APP_ENV' => 'testing']);
        $child->setInput(json_encode([$this->race->target(), $settings, $row->id, $paid])."\n")->setTimeout(40);
        try {
            DB::transaction(function () use ($child, $paid) {
                app(DepositService::class)->callback([
                    'merchant_ref' => 'DEP1', 'reference' => 'T1', 'payment_method_code' => 'QRIS',
                    'total_amount' => 50500, 'fee_customer' => 500, 'fee_merchant' => 0, 'total_fee' => 500,
                    'amount_received' => 50000, 'is_closed_payment' => 1, 'status' => 'PAID', 'paid_at' => $paid,
                ]);
                $child->start();
                $this->assertTrue($child->waitUntil(fn () => str_contains($child->getOutput(), "\n")), $child->getErrorOutput());
                [$connection, $status] = json_decode($child->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertNotSame((int) DB::selectOne('select connection_id() as id')->id, (int) $connection);
                $this->assertSame('unpaid', $status);
            });
            $this->assertSame(0, $child->wait(), $child->getErrorOutput());
            $this->assertSame('paid', $row->refresh()->status);
            $this->assertSame('paid', $row->check_result);
            $this->assertFalse($row->needs_review);
            $this->assertDatabaseCount('balance_mutations', 1);
            $this->assertDatabaseHas('balance_mutations', ['reference_id' => $row->id, 'amount' => 50000, 'balance_after' => 50000]);
            $this->assertSame(50000, app(WalletService::class)->amount($user->id));
        } finally {
            $child->stop();
        }
    }
}
