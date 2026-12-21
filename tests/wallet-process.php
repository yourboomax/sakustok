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
