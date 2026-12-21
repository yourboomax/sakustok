<?php

use App\Models\Deposit;
use App\Services\Deposits\DepositService;
use App\Services\Deposits\TripayDetail;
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
$row = Deposit::findOrFail($id);
// Induk tes berjalan di dalam transaksi yang belum commit, sehingga saklar aktivasi deposit
// belum terlihat dari proses anak. Tagihan live yang sudah terikat bukti invoice menunjukkan
// induk memang membuka deposit, jadi proses anak memakai keadaan yang sama.
if (DB::table('settings')->where('key', 'deposits_activation')->value('value') === 'on'
    || ($row->environment === 'live' && $row->invoice_mac !== null)) {
    config(['h2h.deposit_test_activation' => true]);
}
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
