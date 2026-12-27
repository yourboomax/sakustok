<?php

use App\Models\User;
use App\Services\ApprovalService;
use App\Services\Deposits\BinanceReview;
use App\Services\H2hException;
use App\Services\TwoFactorService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\RaceDatabase;

require __DIR__.'/../vendor/autoload.php';

[$target, $settings, $userId, $task, $id, $reference] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$race = RaceDatabase::child($target, webhooks: false);
$app = require __DIR__.'/../bootstrap/app.php';
$race->configure($app);
$app->make(Kernel::class)->bootstrap();
$race->verify();
Http::preventStrayRequests();
config($settings);
$user = User::findOrFail($userId);
echo DB::selectOne('select connection_id() as id')->id."\n";
flush();

try {
    if ($task === 'proof') {
        app(BinanceReview::class)->submit($user, $id, $reference);
        echo 'submitted';
    } elseif ($task === 'approve') {
        $otp = app(TwoFactorService::class)->code(UserFactory::OTP_SECRET, intdiv(now()->timestamp, 30));
        echo app(ApprovalService::class)->approve($user, $id, (string) Str::uuid(), 'Verifikasi riwayat simulasi', $otp, ['reference' => $reference]);
    }
} catch (H2hException $e) {
    echo 'conflict-'.$e->http;
}
