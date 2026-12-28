<?php

// Aktor proses terpisah untuk TransactionConcurrencyTest. Hanya transport palsu dan identitas fiktif.

use App\Jobs\ProcessTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminTransactionService;
use App\Services\ApprovalService;
use App\Services\H2hException;
use App\Services\LogRetention;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\Suppliers\DigiflazzSendLock;
use App\Services\TransactionProcessor;
use App\Services\TwoFactorGate;
use App\Services\TwoFactorService;
use App\Services\WalletService;
use App\Services\WebhookService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\RaceDatabase;

require __DIR__.'/../vendor/autoload.php';

[$target, $time, $op] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$race = RaceDatabase::child($target, webhooks: false);
$app = require __DIR__.'/../bootstrap/app.php';
$race->configure($app);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$race->verify();
Http::preventStrayRequests();
if ($op['mode'] !== 'worker') {
    Queue::fake();
}
config(['h2h.driver' => 'digiflazz', 'h2h.testing' => false, 'h2h.username' => 'buyer-a',
    'h2h.key' => 'dummy', 'h2h.callback_secret' => 'test-only']);
if ($op['mode'] !== 'worker') {
    Carbon::setTestNow($time); // Worker antrean memakai jam nyata agar jeda rilis benar-benar ditunggu.
}
// Transaksi terluar yang dibatalkan. Nol berarti tidak ada kebuntuan yang diam-diam dicoba ulang.
$rollbacks = 0;
Event::listen(TransactionRolledBack::class, static function ($event) use (&$rollbacks) {
    $rollbacks += $event->connection->transactionLevel() === 0 ? 1 : 0;
});
if (isset($op['cache'])) {
    // Kunci job dibagi lintas proses lewat tabel cache_locks di basis data uji yang sama.
    config(['cache.default' => 'database', 'cache.stores.database.connection' => config('database.default'),
        'cache.stores.database.lock_connection' => config('database.default')]);
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    Cache::clearResolvedInstances();
}
$processor = app(TransactionProcessor::class);
if (isset($op['after_lock'])) {
    // Jam bergeser tepat sesudah GET_LOCK sesi pengiriman diperoleh (antrean kunci melewati 15 menit),
    // sebelum pemeriksaan izin kirim. GET_LOCK memakai PDO langsung, jadi kaitnya di driver.
    $driver = new class($op['after_lock']) extends DigiflazzDriver
    {
        public function __construct(private string $afterLock) {}

        public function sendGuarded(array $request, int $orderId, DigiflazzSendLock $lock, Closure $allowed): ?array
        {
            return parent::sendGuarded($request, $orderId, $lock, function () use ($allowed) {
                Carbon::setTestNow($this->afterLock);

                return $allowed();
            });
        }
    };
    $processor = new TransactionProcessor(app(WalletService::class), $driver, app(WebhookService::class));
}
$supplier = static function () use ($op) {
    Http::fake(['https://api.digiflazz.com/v1/transaction' => static function (ClientRequest $request, array $options) use ($op) {
        if (isset($options['progress'])) {
            $options['progress'](0, 0, 1, 1);
        }
        // Catat setiap POST yang benar-benar sampai ke pemasok palsu, lintas proses.
        file_put_contents($op['posts'], $request['ref_id']."\n", FILE_APPEND | LOCK_EX);
        if (($op['die'] ?? null) === 'after-send') {
            exit(88); // Pemasok sudah menerima permintaan; worker mati sebelum respons diproses.
        }

        $identity = array_intersect_key($request->data(), array_flip(['ref_id', 'customer_no', 'buyer_sku_code']));

        return Http::response(['data' => [...$identity, ...$op['reply']]]);
    }]);
};

// Layanan admin dipanggil lewat HTTP. Audit dan pembatas 2FA memakai IP permintaan.
$app->instance('request', Request::create('/admin', 'POST', server: ['REMOTE_ADDR' => '127.0.0.1']));

// Baris pertama selalu ID koneksi agar induk dapat mengamati antrean kunci proses ini.
echo DB::selectOne('select connection_id() as id')->id."\n";
flush();

$result = match ($op['mode']) {
    'social-status' => (function () use ($op) {
        config(['h2h.driver' => 'omnisaku', 'h2h.shared_account' => false,
            'partners.omnisaku' => ['mode' => 'live', 'orders' => false, 'directory' => $op['directory']]]);
        Http::fake(['https://omnisaku.com/api/partner/v1/h2h/status' => Http::response([
            'success' => true, 'environment' => 'live', 'data' => $op['response'],
        ])]);

        return app(TransactionProcessor::class)->refreshPartnerOrder($op['response']['reference']) ? 'ok' : 'rejected';
    })(),
    'prune' => (function () {
        app(LogRetention::class)->prune([], false);

        return 'pruned';
    })(),
    'password' => (function () use ($app, $op) {
        // Akun dimuat sebelum promosi dikomit, seperti sesi yang perannya sudah usang.
        $user = User::findOrFail($op['user']);
        $role = $user->role;
        $request = Request::create('/password', 'PUT', array_filter([
            'current_password' => 'password', 'otp' => $op['otp'] ?? null,
        ]), server: ['REMOTE_ADDR' => '127.0.0.1']);
        $app->instance('request', $request);
        // Sesudah instance(): pengikatan ulang request memasang resolver bawaan auth.
        $request->setUserResolver(fn () => $user);
        try {
            app(TwoFactorGate::class)->changePassword($request, 'another-Strong1!');

            return [$role, 'ok'];
        } catch (ValidationException $error) {
            return [$role, array_key_first($error->errors())];
        }
    })(),
    'recovery' => DB::transaction(fn () => app(TwoFactorGate::class)
        ->consumeRecovery($op['admin'], $op['code'])) ? 'ok' : 'denied',
    'admin' => (function () use ($op) {
        try {
            app(AdminTransactionService::class)->handle(User::findOrFail($op['admin']), Transaction::findOrFail($op['order']), $op['action'], 'Uji konkurensi', (string) Str::uuid());

            return 'ok';
        } catch (H2hException $error) {
            return $error->reason;
        }
    })(),
    'poll' => (function () use ($processor) {
        $processor->poll();

        return 'polled';
    })(),
    'hook' => (function () use ($op) {
        Http::fake(['https://1.1.1.1/receive' => function () use ($op) {
            file_put_contents($op['log'], "sent\n", FILE_APPEND | LOCK_EX);

            return Http::response('', 200);
        }]);
        $service = app(WebhookService::class);
        if ($op['deliver']) {
            $service->deliver($op['id']);

            return 'delivered';
        }
        try {
            $service->resendEvent(User::findOrFail($op['admin']), Transaction::findOrFail($op['order']), $op['event'], 'Uji pengiriman', (string) Str::uuid());

            return 'queued';
        } catch (H2hException $error) {
            return $error->reason;
        }
    })(),
    'callback' => (function () use ($kernel, $op) {
        $body = json_encode(['data' => $op['data']]);

        return (string) $kernel->handle(Request::create('/api/callbacks/digiflazz', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE' => 'sha1='.hash_hmac('sha1', $body, 'test-only'),
        ], $body))->getStatusCode();
    })(),
    'settle' => app(TransactionProcessor::class)->settleStoppedSend($op['trx_id'], $op['token'], $op['admin'], 'Uji konkurensi',
        app(TwoFactorService::class)->code(UserFactory::OTP_SECRET, intdiv(now()->timestamp, 30)), $op['release'] ?? false) ? 'settled' : 'refused',
    'reset-admin' => (function () use ($op) {
        try {
            app(TwoFactorGate::class)->resetAdmin(User::findOrFail($op['target']), User::findOrFail($op['admin']), 'Ponsel hilang', $op['otp']);

            return 'reset';
        } catch (H2hException $error) {
            return $error->reason;
        }
    })(),
    'approve' => (function () use ($op) {
        try {
            app(ApprovalService::class)->approve(User::findOrFail($op['admin']), $op['approval'], $op['decision'] ?? (string) Str::uuid(), 'Uji konkurensi', $op['otp'], $op['check'] ?? []);

            return 'ok';
        } catch (H2hException $error) {
            return $error->reason;
        }
    })(),
    'propose' => (function () use ($op) {
        try {
            return (string) app(ApprovalService::class)->propose(User::findOrFail($op['admin']), $op['type'], $op['target'], $op['input'] ?? [], $op['reason'], $op['request'], $op['otp']);
        } catch (H2hException $error) {
            return $error->reason;
        }
    })(),
    // Pemanggil langsung WalletService, tanpa lewat ApprovalService atau TransactionProcessor.
    'refund' => (function () use ($op) {
        try {
            app(WalletService::class)->refund(Transaction::findOrFail($op['order']), $op['approval']);

            return 'ok';
        } catch (H2hException $error) {
            return $error->reason;
        }
    })(),
    'fail-and-refund' => (function () use ($op) {
        try {
            return app(WalletService::class)->failAndRefund(Transaction::findOrFail($op['order']), [
                'message' => 'Transaksi gagal.', 'cost' => 1, 'needs_review' => false, 'finalized_at' => now(),
            ]) ? 'ok' : 'final';
        } catch (H2hException $error) {
            return $error->reason;
        }
    })(),
    // Worker antrean basis data sungguhan: satu proses, beberapa putaran, jam nyata.
    'worker' => (function () use ($app, $op, $supplier) {
        $supplier();
        config(['queue.default' => 'database']); // Webhook lanjutan masuk antrean lain, tidak dijalankan worker ini.
        $runs = [];
        Event::listen(JobProcessed::class, static function (JobProcessed $event) use (&$runs) {
            $runs[] = [$event->job->attempts(), $event->job->isReleased() ? 'released' : 'done', getmypid()];
        });
        $app->make(ConsoleKernel::class)->call('queue:work', ['connection' => 'database', '--queue' => 'poller',
            '--sleep' => 1, '--max-jobs' => $op['jobs'], '--max-time' => 40, '--timeout' => 0]);

        return $runs;
    })(),
    'job' => (function () use ($op, $supplier) {
        // Job antrean asli (bukan process langsung) dengan kunci job di cache basis data bersama.
        $supplier();
        $job = (new ProcessTransaction($op['order'], $op['check'] ?? null))->withFakeQueueInteractions();
        $job->handle(app(TransactionProcessor::class));

        return $job->job->isReleased() ? 'released' : ($job->job->hasFailed() ? 'failed' : 'done');
    })(),
    'process' => (function () use ($op, $supplier, $processor) {
        $supplier();
        if (($op['die'] ?? null) === 'before-io') {
            Event::listen(TransactionCommitted::class, static function () {
                exit(87); // Pemilihan upaya dikomit; worker mati sebelum klaim dan I/O.
            });
        }
        $processor->process($op['order']);

        return 'done';
    })(),
};

echo 'RESULT '.json_encode([$result, $op['mode'] === 'worker' ? 0 : Queue::pushed(ProcessTransaction::class)->count(), $rollbacks])."\n";
