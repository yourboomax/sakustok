<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\RaceDatabase;

require __DIR__.'/../vendor/autoload.php';

[$target, $time, $status, $stop] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$race = RaceDatabase::child($target, webhooks: true);
$app = require __DIR__.'/../bootstrap/app.php';
$race->configure($app);
$app->make(Kernel::class)->bootstrap();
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
$job = $race->popWebhook();
if ($stop) {
    $event = $stop === 'before' ? TransactionCommitted::class : ResponseReceived::class;
    Event::listen($event, function () use ($job, &$posts) {
        echo json_encode([$job->getJobId(), $job->attempts(), $posts], JSON_THROW_ON_ERROR);
        exit(0); // Proses berakhir tanpa ack antrean atau penyimpanan hasil.
    });
}
$job->fire();
echo json_encode([$job->getJobId(), $job->attempts(), $posts], JSON_THROW_ON_ERROR);
