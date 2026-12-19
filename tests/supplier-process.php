<?php

use App\Models\TransactionAttempt;
use App\Services\TransactionProcessor;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (! $app->environment('testing')) {
    exit(1);
}
Http::preventStrayRequests();
Queue::fake();
[$database, $time, $request, $rc] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'mysql', 'database.connections.mysql' => $database,
    'h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'buyer-a',
    'h2h.key' => 'dummy', 'h2h.callback_secret' => 'test-only']);
Carbon::setTestNow($time);
if ($rc === 'stop') {
    Http::fake(['https://api.digiflazz.com/v1/transaction' => static function () {
        exit(88);
    }]);
    $attempt = TransactionAttempt::where('supplier_ref_id', $request['ref_id'])->sole();
    $app->make(TransactionProcessor::class)->process($attempt->transaction_id);
    exit(1);
}
$body = json_encode(['data' => [...$request, 'status' => $rc === '00' ? 'Sukses' : 'Gagal', 'rc' => $rc, 'sn' => 'OK']]);
echo DB::selectOne('select connection_id() as id')->id."\n";
fflush(STDOUT);
$response = $kernel->handle(Request::create('/api/callbacks/digiflazz', 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $body, 'test-only'),
], $body));
if (! $response->isSuccessful()) {
    fwrite(STDERR, 'HTTP '.$response->getStatusCode());
    exit(1);
}
