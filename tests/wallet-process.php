<?php

use App\Models\Transaction;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\CatalogService;
use App\Services\H2hException;
use App\Services\TransactionService;
use App\Services\WalletService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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

if (is_array($operation) && isset($operation['access'])) {
    Queue::fake();
    $id = DB::selectOne('select connection_id() as id')->id;
    $snapshot = app(WalletService::class)->amount($user);
    $notified = false;
    DB::listen(function ($query) use ($id, $snapshot, &$notified) {
        // Lolos middleware H2H, belum boleh mengambil kunci akun yang dipegang induk.
        if (! $notified && str_contains(str_replace(['"', chr(96)], '', $query->sql), 'from products ')) {
            $notified = true;
            echo json_encode([$id, $snapshot])."\n";
            flush();
        }
    });
    $raw = json_encode(['ref_id' => 'KEY-RACE', 'sku' => 'ML86', 'destination' => '0012345', 'zone' => '1001']);
    $time = (string) now()->timestamp;
    $request = Request::create('/api/v1/transactions', 'POST', [], [], [], [
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_X_API_KEY' => $operation['access']['key'],
        'HTTP_X_TIMESTAMP' => $time,
        'HTTP_X_SIGNATURE' => hash_hmac('sha256', $time.'.'.$raw, $operation['access']['secret']),
        'CONTENT_TYPE' => 'application/json',
    ], $raw);
    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    echo json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['code'];
    Queue::assertNothingPushed();
    exit;
}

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
            // Koreksi saldo hanya lewat persetujuan dua admin: proses ini adalah pemeriksa.
            app(ApprovalService::class)->approve($admin, $operation['approval'], (string) Str::uuid(), 'Koreksi uji', $operation['otp']);
        });
        echo 'ok';
    } catch (H2hException $e) {
        echo $e->reason;
    }
    exit;
}

if (is_array($operation) && (isset($operation['review']) || isset($operation['redeem']))) {
    config(['h2h.member_transfers' => true]);
    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    try {
        echo DB::transaction(function () use ($user, $operation) {
            $wallet = app(WalletService::class);
            $member = User::findOrFail($user);
            echo json_encode([DB::selectOne('select connection_id() as id')->id, $wallet->amount($user)])."\n";
            flush();
            if (isset($operation['redeem'])) {
                return $wallet->redeemVoucher($member, $operation['redeem'])->status;
            }

            return $wallet->confirmTransfer($member, $operation['review'], '150029')['duplicate'] ? 'duplicate' : 'new';
        });
    } catch (H2hException $error) {
        echo $error->reason;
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
            $quote = app(CatalogService::class)->product('ML86', 'production');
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
