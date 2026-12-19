<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    exit(1);
}
[$connection, $time, $status, $stop] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'isolated', 'database.connections.isolated' => $connection,
    'queue.default' => 'database', 'queue.connections.database.retry_after' => 90]);
Carbon::setTestNow(Carbon::createFromTimestamp($time, config('app.timezone')));
Http::preventStrayRequests();
$posts = 0;
Http::fake(function (Request $request) use (&$posts, $status) {
    if (DB::transactionLevel() || $request->method() !== 'POST') {
        throw new LogicException('Unexpected transport');
    }
    $posts++;

    return Http::response('', $status);
});
$job = Queue::pop('webhooks');
if ($stop) {
    $event = $stop === 'before' ? TransactionCommitted::class : ResponseReceived::class;
    Event::listen($event, function () use ($job, &$posts) {
        echo json_encode([$job->getJobId(), $job->attempts(), $posts], JSON_THROW_ON_ERROR);
        exit(0); // Proses berakhir tanpa ack antrean atau penyimpanan hasil.
    });
}
$job->fire();
echo json_encode([$job->getJobId(), $job->attempts(), $posts], JSON_THROW_ON_ERROR);
