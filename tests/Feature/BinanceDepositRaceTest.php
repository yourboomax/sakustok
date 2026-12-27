<?php

namespace Tests\Feature;

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\BinanceReview;
use App\Services\Deposits\DepositService;
use App\Services\LedgerInspection;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\RaceTestCase;

final class BinanceDepositRaceTest extends RaceTestCase
{
    private array $settings;

    /** Kedua proses terhubung pada koneksi InnoDB masing-masing ketika kunci induk dilepas. */
    private function concurrently(array $jobs, array $bills): array
    {
        $children = [];
        try {
            DB::transaction(function () use ($jobs, $bills, &$children) {
                Deposit::whereKey($bills)->orderBy('id')->lockForUpdate()->get();
                $connections = [DB::selectOne('select connection_id() as id')->id];
                foreach ($jobs as $job) {
                    $child = new Process([PHP_BINARY, base_path('tests/binance-process.php')], base_path(), ['APP_ENV' => 'testing']);
                    $children[] = $child;
                    $child->setInput(json_encode([$this->race->target(), $this->settings, ...$job], JSON_THROW_ON_ERROR)."\n")->setTimeout(30);
                    $child->start();
                    $this->assertTrue($child->waitUntil(fn () => str_contains($child->getOutput(), "\n")), $child->getErrorOutput());
                    $connections[] = (int) $child->getOutput();
                }
                $this->assertCount(3, array_unique($connections));
            });
            $results = [];
            foreach ($children as $child) {
                $this->assertSame(0, $child->wait(), $child->getErrorOutput());
                $results[] = explode("\n", $child->getOutput())[1];
            }

            return $results;
        } finally {
            foreach ($children as $child) {
                $child->stop();
            }
        }
    }

    public function test_different_invoices_cannot_share_proof_or_credit_one_incoming_transfer_twice(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Memerlukan MySQL InnoDB.');
        }
        $user = User::factory()->create(['role' => 'member']);
        $this->settings = [
            'h2h.driver' => 'mock', 'h2h.tripay.live' => false, 'binance.enabled' => true,
            'binance.members' => (string) $user->id, 'binance.pay_id' => 'DEMO0001',
            'binance.account' => 'Simulasi', 'binance.minutes' => '30', 'binance.spread' => '2',
        ];
        config($this->settings);
        $this->activateDeposits();
        Http::preventStrayRequests();
        Http::fake(['https://indodax.com/api/ticker/usdtidr' => Http::response(['ticker' => ['last' => '16000', 'server_time' => now()->timestamp]])]);
        $service = app(DepositService::class);
        $input = ['method' => 'BINANCE', 'amount' => 500000];
        $bills = [];
        foreach ([1, 2] as $_) {
            $quote = $service->preview($user, $input);
            $bills[] = $service->create($user, $input + ['quote' => $quote['quote'], 'terms' => '1'])->id;
        }
        $proofs = $this->concurrently([
            [$user->id, 'proof', $bills[0], 'SIM-ABC123'],
            [$user->id, 'proof', $bills[1], 'simabc123'],
        ], $bills);
        $this->assertEqualsCanonicalizing(['submitted', 'conflict-409'], $proofs);
        $unsubmitted = Deposit::whereNull('manual_submitted_at')->sole();
        app(BinanceReview::class)->submit($user, $unsubmitted->id, 'SECOND-SIM-012');
        $jobs = [];
        foreach ($bills as $id) {
            $maker = User::factory()->create(['role' => 'admin']);
            $checker = User::factory()->create(['role' => 'admin']);
            $approval = $this->propose($maker, BinanceReview::ACTION, $id, ['result' => 'paid', 'receipt' => 'RECEIPT-010']);
            $jobs[] = [$checker->id, 'approve', $approval, 'RECEIPT-010'];
        }
        $this->assertEqualsCanonicalizing(['approved', 'conflict-409'], $this->concurrently($jobs, $bills));
        $this->assertSame(500000, app(WalletService::class)->amount($user->id));
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertSame(1, Deposit::where('status', 'paid')->count());
        $this->assertSame(1, DB::table('approval_requests')->where('status', 'pending')->whereNull('executed_at')->count());
        $this->assertSame(0, array_sum(app(LedgerInspection::class)->counts()));
    }
}
