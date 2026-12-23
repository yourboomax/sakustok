<?php

use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Queue;
use App\Services\H2hException;
use App\Services\WalletService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\RaceDatabase;

require __DIR__.'/../vendor/autoload.php';

[$target, $user, $operation] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$race = RaceDatabase::child($target, webhooks: false);
$app = require __DIR__.'/../bootstrap/app.php';
$race->configure($app);
$app->make(Kernel::class)->bootstrap();
$race->verify();
Http::preventStrayRequests();
config(['h2h.driver' => 'mock']);

if (is_array($operation) && isset($operation['adjust'])) {
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    try {
        DB::transaction(function () use ($user, $operation) {
            $admin = User::findOrFail($operation['adjust']);
            $member = User::findOrFail($user);
            if (! $admin->isAdmin()) {
                throw new RuntimeException('Admin sudah tidak aktif pada awal permintaan.');
            }
            $wallet = app(WalletService::class);
            echo json_encode([DB::selectOne('select connection_id() as id')->id, $wallet->amount($user)])."\n";
            flush();
            $wallet->adjust($admin, $member, 1000, 'Koreksi uji');
        });
        echo 'ok';
    } catch (H2hException $e) {
        echo $e->reason;
    }
    exit;
}

if (is_array($operation) && isset($operation['channel'])) {
    Queue::fake();
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    try {
        $price = DB::transaction(function () use ($user, $operation) {
            // Snapshot lama tetap terlihat pada SELECT biasa, walau admin sudah commit.
            $member = User::findOrFail($user);
            $quote = app(\App\Services\CatalogService::class)->product('ML86', 'production');
            if ($quote->price->price !== 19500 || ! $quote->needs_zone || $quote->sellers->count() !== 1) {
                throw new RuntimeException('Penawaran awal tidak sesuai.');
            }
            echo json_encode([DB::selectOne('select connection_id() as id')->id, app(WalletService::class)->amount($user)])."\n";
            flush();

            return app(TransactionService::class)->create($member, $operation['input'], 'production', $operation['channel'])->price;
        });
        echo 'price:'.$price;
    } catch (H2hException $e) {
        Queue::assertNothingPushed();
        echo $e->reason;
    }
    exit;
}

if (is_array($operation)) {
    Queue::fake();
    $snapshot = app(WalletService::class)->amount($user);
    $id = DB::selectOne('select connection_id() as id')->id;
    DB::connection()->beforeExecuting(function ($sql) use ($id, $snapshot) {
        if (str_starts_with($sql, 'insert into `transactions`')) {
            echo json_encode([$id, $snapshot])."\n";
            flush();
        }
    });
    $order = app(TransactionService::class)->create(User::findOrFail($user), $operation);
    Queue::assertNothingPushed();
    echo $order->ref_id;
    exit;
}

try {
    DB::transaction(function () use ($user, $operation) {
        $wallet = app(WalletService::class);
        // Baca sebelum proses induk mengonfirmasi pembekuan. Snapshot koneksi ini masih aktif.
        if ($operation === 'freeze') {
            Queue::fake();
            $snapshot = User::findOrFail($user);
            if ($snapshot->isFrozen()) {
                throw new RuntimeException('Akun sudah beku saat permintaan dimulai.');
            }
        }
        echo json_encode([DB::selectOne('select connection_id() as id')->id, $wallet->amount($user)])."\n";
        flush();
        if ($operation === 'freeze') {
            app(TransactionService::class)->create($snapshot, [
                'ref_id' => 'FREEZE-1', 'sku' => 'FF70', 'destination' => '00123456',
            ]);
        } elseif ($operation === 'credit') {
            $wallet->creditDeposit($user, 2, 7000);
        } else {
            $wallet->purchase(Transaction::findOrFail($operation));
        }
    });
    echo 'ok';
} catch (H2hException $e) {
    echo $e->reason;
}
