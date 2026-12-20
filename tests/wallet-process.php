<?php

use App\Models\Transaction;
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

try {
    DB::transaction(function () use ($user, $operation) {
        $wallet = app(WalletService::class);
        echo json_encode([DB::selectOne('select connection_id() as id')->id, $wallet->amount($user)])."\n";
        flush();
        if ($operation === 'credit') {
            $wallet->creditDeposit($user, 2, 7000);
        } else {
            $wallet->purchase(Transaction::findOrFail($operation));
        }
    });
    echo 'ok';
} catch (H2hException $e) {
    echo $e->reason;
}
