<?php

use App\Models\Deposit;
use App\Models\User;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayDetail;
use App\Services\H2hException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\RaceDatabase;

require __DIR__.'/../vendor/autoload.php';

[$target, $settings, $id, $paid] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$race = RaceDatabase::child($target, webhooks: false);
$app = require __DIR__.'/../bootstrap/app.php';
$race->configure($app);
$app->make(Kernel::class)->bootstrap();
$race->verify();
Http::preventStrayRequests();
config($settings);
if ($paid === 'create') {
    $member = User::findOrFail($id);
    $connection = DB::selectOne('select connection_id() as id')->id;
    DB::connection()->beforeExecuting(function ($sql) use ($connection) {
        if (str_contains($sql, 'users') && str_contains($sql, 'for update')) {
            echo $connection."\n";
            flush();
        }
    });
    Http::fake(['*' => Http::response([], 503)]);
    try {
        app(DepositService::class)->create($member, ['method' => 'QRIS', 'amount' => 50000]);
        throw new RuntimeException('Tagihan baru tetap dibuat.');
    } catch (H2hException $e) {
        echo Http::recorded()->isEmpty() ? $e->reason : 'gateway-called';
    }
    exit;
}
$row = Deposit::findOrFail($id);
Http::fake(function () use ($row, $paid) {
    echo json_encode([DB::selectOne('select connection_id() as id')->id, $row->status])."\n";
    flush();

    return Http::response(['success' => true, 'data' => [
        'reference' => 'T1', 'merchant_ref' => 'DEP1', 'payment_method' => 'QRIS',
        'amount' => 50500, 'fee_customer' => 500, 'fee_merchant' => 0, 'total_fee' => 500,
        'amount_received' => 50000, 'status' => 'PAID', 'paid_at' => (string) $paid,
        'expired_time' => $row->expired_at->timestamp, 'customer_email' => $row->user->email,
    ]]);
});
app(DepositService::class)->reconcile($row, app(TripayDetail::class), false);
