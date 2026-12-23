<?php

namespace Tests\Feature;

use App\Models\Balance;
use App\Models\BalanceMutation;
use App\Models\Deposit;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AdminOperations;
use App\Services\H2hException;
use App\Services\Suppliers\DigiflazzDriver;
use App\Services\WalletService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletDriverLimiterHygieneTest extends TestCase
{
    use RefreshDatabase;

    public function test_stale_admin_cannot_debit_a_member_after_losing_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $member = User::factory()->create();
        $wallet = app(WalletService::class);
        $wallet->creditDeposit($member->id, 1, 15000);
        User::whereKey($admin->id)->update(['role' => 'member']);
        try {
            $wallet->adjust($admin, $member, -5000, 'Koreksi transfer');
            $this->fail('Peran lama masih diterima.');
        } catch (H2hException $error) {
            $this->assertSame('13', $error->reason);
        }
        $this->assertSame(15000, $wallet->amount($member->id));
        $this->assertDatabaseCount('balance_mutations', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'balance.adjusted']);
    }

    public function test_wallet_operations_record_accurate_balance_after_and_keep_ledger_consistent(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $wallet = app(WalletService::class);
        $product = Product::create([
            'sku' => 'WLT-1', 'name' => 'Produk Uji', 'brand' => 'Uji',
            'environment' => 'mock', 'status' => 'active',
        ]);

        // Kredit pertama pada user tanpa baris balances.
        $wallet->creditDeposit($user->id, 1, 50000);
        $wallet->creditDeposit($user->id, 2, 10000);
        $this->assertSame(1, Balance::where('user_id', $user->id)->count());
        $this->assertSame(60000, $wallet->amount($user->id));

        $trx = Transaction::create([
            'trx_id' => 'SKSWLT1', 'user_id' => $user->id, 'ref_id' => 'REF-WLT-1',
            'sku' => 'WLT-1', 'environment' => 'mock', 'max_cost' => 15000,
            'product_id' => $product->id, 'destination' => '08123456789',
            'price' => 20000, 'cost' => 15000, 'status' => 'pending',
            'channel' => 'panel', 'mode' => 'production', 'buyer_hash' => str_repeat('a', 64),
        ]);

        $wallet->purchase($trx);
        $wallet->refund($trx);
        $wallet->adjust($admin, $user, -5000, 'Koreksi uji M2-2.1', (string) Str::uuid());

        $mutations = BalanceMutation::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertSame([50000, 60000, 40000, 60000, 55000], $mutations->pluck('balance_after')->all());
        $this->assertSame(55000, $wallet->amount($user->id));
        $this->assertSame(55000, (int) $mutations->sum('amount'));
    }

    public function test_insufficient_balance_and_duplicate_ledger_roll_back_atomically(): void
    {
        $user = User::factory()->create();
        $wallet = app(WalletService::class);
        $product = Product::create([
            'sku' => 'WLT-2', 'name' => 'Produk Uji 2', 'brand' => 'Uji',
            'environment' => 'mock', 'status' => 'active',
        ]);

        $wallet->creditDeposit($user->id, 10, 15000);

        $trx = Transaction::create([
            'trx_id' => 'SKSWLT2', 'user_id' => $user->id, 'ref_id' => 'REF-WLT-2',
            'sku' => 'WLT-2', 'environment' => 'mock', 'max_cost' => 18000,
            'product_id' => $product->id, 'destination' => '08123456789',
            'price' => 20000, 'cost' => 18000, 'status' => 'pending',
            'channel' => 'panel', 'mode' => 'production', 'buyer_hash' => str_repeat('b', 64),
        ]);

        try {
            $wallet->purchase($trx);
            $this->fail('Debit melebihi saldo harus ditolak.');
        } catch (H2hException $exception) {
            $this->assertSame('20', $exception->reason);
        }

        $this->assertSame(15000, $wallet->amount($user->id));
        $this->assertSame(1, BalanceMutation::where('user_id', $user->id)->count());

        try {
            $wallet->refund($trx);
            $this->fail('Refund tanpa debit berhasil.');
        } catch (H2hException $exception) {
            $this->assertSame('24', $exception->reason);
        }

        // Kredit deposit ganda dengan reference_id sama wajib gagal dan membatalkan increment saldo.
        try {
            $wallet->creditDeposit($user->id, 10, 15000);
            $this->fail('Mutasi deposit duplikat harus ditolak unique_ledger_entry.');
        } catch (QueryException) {
        }

        $this->assertSame(15000, $wallet->amount($user->id));
        $this->assertSame(1, BalanceMutation::where('user_id', $user->id)->count());
        $this->assertSame(15000, (int) BalanceMutation::where('user_id', $user->id)->sum('amount'));
    }

    public function test_digiflazz_balance_parses_valid_integers_and_digit_strings_only(): void
    {
        Http::preventStrayRequests();
        config([
            'h2h.username' => 'buyer-test',
            'h2h.key' => 'prod-key',
            'h2h.catalog_key' => null,
        ]);
        $driver = new DigiflazzDriver;

        $overflow = PHP_INT_SIZE === 8 ? '9223372036854775808' : '2147483648';
        $validCases = [
            [5000, 5000],
            [0, 0],
            ['500000', 500000],
            ['0', 0],
            [PHP_INT_MAX, PHP_INT_MAX],
            [(string) PHP_INT_MAX, PHP_INT_MAX],
        ];
        $invalidCases = [
            -1, '-500', '500.5', '500.0', 500.5, true, false, null,
            '', ' 500', '500 ', ' 500 ', '1e5', '1E5', 'abc', '0500', '00', $overflow,
        ];

        $sequence = Http::sequence();
        foreach ($validCases as [$raw]) {
            $sequence->push(['data' => ['deposit' => $raw]]);
        }
        foreach ($invalidCases as $raw) {
            $sequence->push(['data' => ['deposit' => $raw]]);
        }
        $sequence->push('{"data":{"deposit":500.0}}', 200, ['Content-Type' => 'application/json']);
        Http::fake(['https://api.digiflazz.com/v1/cek-saldo' => $sequence]);

        foreach ($validCases as [$raw, $expected]) {
            $result = $driver->balance();
            $this->assertIsInt($result, 'Nilai valid harus bertipe int: '.json_encode($raw));
            $this->assertSame($expected, $result);
        }
        foreach ($invalidCases as $raw) {
            $this->assertNull($driver->balance(), 'Nilai harus ditolak: '.json_encode($raw));
        }
        $this->assertNull($driver->balance(), 'JSON float 500.0 harus ditolak.');
    }

    public function test_admin_operations_refresh_stores_numeric_string_balance_as_integer(): void
    {
        Http::preventStrayRequests();
        config([
            'h2h.driver' => 'digiflazz',
            'h2h.testing' => false,
            'h2h.username' => 'buyer-test',
            'h2h.key' => 'prod-key',
            'h2h.catalog_key' => null,
            'h2h.callback_secret' => 'cb-secret',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        Http::fake([
            'https://api.digiflazz.com/v1/cek-saldo' => Http::sequence()
                ->push(['data' => ['deposit' => '250000']])
                ->push(['data' => ['deposit' => '250.5']]),
        ]);
        app(AdminOperations::class)->refresh($admin, new DigiflazzDriver);

        $saved = json_decode(DB::table('settings')->where('key', 'supplier_balance')->value('value'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsInt($saved['amount']);
        $this->assertSame(250000, $saved['amount']);

        try {
            app(AdminOperations::class)->refresh($admin, new DigiflazzDriver);
            $this->fail('Respons desimal harus ditolak.');
        } catch (H2hException $exception) {
            $this->assertSame(503, $exception->http);
        }

        $stillSaved = json_decode(DB::table('settings')->where('key', 'supplier_balance')->value('value'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(250000, $stillSaved['amount']);
    }

    public function test_route_rate_limiter_prefixes_are_distinct_and_preserve_limits(): void
    {
        /** @var Router $router */
        $router = app('router');
        $expected = [
            'company.contact' => 'throttle:5,1,contact-store',
            'company.subscribe' => 'throttle:5,1,newsletter-store',
            'company.testimonial' => 'throttle:3,1,testimonials-store',
            'prices.favorite' => 'throttle:90,1,prices-favorite',
            'orders.store' => 'throttle:30,1,orders-store',
            'deposits.store' => 'throttle:5,1,deposits-store',
            'deposits.continue' => 'throttle:10,1,deposits-continue',
            'verification.verify' => 'throttle:6,1,verification-verify',
            'verification.send' => 'throttle:6,1,verification-send',
            'admin.products.save' => 'throttle:30,1,admin-actions',
            'credentials.store' => 'throttle:5,1,credentials-store',
            'credentials.destroy' => 'throttle:5,1,credentials-revoke',
            'client.csv' => 'throttle:10,1,client-csv',
            'orders.export' => 'throttle:10,1,history-csv',
        ];

        foreach ($expected as $name => $throttle) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route {$name} tidak ditemukan.");
            $this->assertContains($throttle, $route->gatherMiddleware(), "Route {$name} harus memakai {$throttle}.");
        }
    }

    public function test_deposit_rate_limiter_does_not_exhaust_continue_testimonial_or_order_buckets(): void
    {
        $user = User::factory()->create();
        $deposit = Deposit::create([
            'merchant_ref' => 'DEP-LIM-1',
            'user_id' => $user->id,
            'environment' => 'mock',
            'method' => 'QRIS',
            'amount' => 10000,
            'fee' => 0,
            'status' => 'unpaid',
            'expired_at' => now()->addHour(),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)->post('/deposit', ['method' => 'QRIS', 'amount' => 10000]);
        }

        $this->actingAs($user)->post('/deposit', ['method' => 'QRIS', 'amount' => 10000])
            ->assertTooManyRequests();

        $this->assertNotSame(429, $this->actingAs($user)->get("/deposit/{$deposit->id}/lanjutkan")->getStatusCode());
        $this->assertNotSame(429, $this->actingAs($user)->post('/testimoni', [
            'display_name' => 'Reseller Uji',
            'quote' => 'Pengujian bucket rate limiter terpisah.',
            'consent' => '1',
        ])->getStatusCode());
        $this->assertNotSame(429, $this->actingAs($user)->post('/order', [
            'ref_id' => 'LIM-ORD-1',
            'sku' => 'ML86',
            'destination' => '123456',
            'max_price' => 20000,
        ])->getStatusCode());
    }

    public function test_verification_send_limiter_does_not_exhaust_verification_verify_bucket(): void
    {
        $user = User::factory()->unverified()->create();
        $verifyUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($user)->post('/email/verification-notification');
        }

        $this->actingAs($user)->post('/email/verification-notification')->assertTooManyRequests();

        $this->assertNotSame(429, $this->actingAs($user)->get($verifyUrl)->getStatusCode());
    }

    public function test_credit_overflow_near_php_int_max_keeps_balance_and_ledger_unchanged(): void
    {
        $user = User::factory()->create();
        $wallet = app(WalletService::class);
        $nearMax = PHP_INT_MAX - 10;

        $wallet->creditDeposit($user->id, 50, $nearMax);

        try {
            $wallet->creditDeposit($user->id, 51, 11);
            $this->fail('Kredit melebihi PHP_INT_MAX harus ditolak.');
        } catch (H2hException $exception) {
            $this->assertSame('99', $exception->reason);
            $this->assertSame('Batas saldo terlampaui.', $exception->getMessage());
        }

        $this->assertSame($nearMax, $wallet->amount($user->id));
        $this->assertSame(1, BalanceMutation::where('user_id', $user->id)->count());
        $this->assertSame($nearMax, (int) BalanceMutation::where('user_id', $user->id)->sum('amount'));
    }

    public function test_missing_user_on_balance_insert_fails_without_overflow_error(): void
    {
        $wallet = app(WalletService::class);

        try {
            $wallet->creditDeposit(999999, 99, 1000);
            $this->fail('Kredit untuk user yang tidak ada harus gagal.');
        } catch (QueryException) {
            // Di SQLite, INSERT OR IGNORE tetap melempar error foreign key (tidak disenyapkan).
        }

        $this->assertSame(0, Balance::where('user_id', 999999)->count());
        $this->assertSame(0, BalanceMutation::where('user_id', 999999)->count());
    }

    // Hapus dalam transaksi yang sama sebelum layanan membaca ulang saldo.
    // DDL trigger akan memicu commit implisit di MySQL.
    private function removeBalanceAfterWrite(User $user, string $operation): void
    {
        $prefix = $operation.' '.DB::connection()->getQueryGrammar()->wrapTable('balances').' ';
        DB::listen(function (QueryExecuted $query) use ($prefix, $user) {
            if (str_starts_with($query->sql, $prefix)) {
                $this->assertSame(1, $query->connection->table('balances')->where('user_id', $user->id)->delete());
            }
        });
    }

    public function test_silently_ignored_balance_insert_without_row_fails_with_503_not_overflow(): void
    {
        $user = User::factory()->create();
        $wallet = app(WalletService::class);

        $this->removeBalanceAfterWrite($user, 'insert into');

        try {
            $wallet->creditDeposit($user->id, 100, 1000);
            $this->fail('Insert terabaikan tanpa baris balances harus gagal 503.');
        } catch (H2hException $exception) {
            $this->assertSame('99', $exception->reason);
            $this->assertSame('Saldo tidak dapat diverifikasi.', $exception->getMessage());
            $this->assertSame(503, $exception->http);
        }

        $this->assertSame(0, Balance::where('user_id', $user->id)->count());
        $this->assertSame(0, BalanceMutation::where('user_id', $user->id)->count());
    }

    public function test_missing_balance_after_update_rolls_back_the_entire_credit(): void
    {
        $user = User::factory()->create();
        $this->removeBalanceAfterWrite($user, 'update');

        try {
            app(WalletService::class)->creditDeposit($user->id, 1, 1000);
            $this->fail('Saldo akhir yang hilang tidak boleh dianggap nol.');
        } catch (H2hException $exception) {
            $this->assertSame(503, $exception->http);
        }
        $this->assertDatabaseCount('balances', 0);
        $this->assertDatabaseCount('balance_mutations', 0);
    }

    public function test_deposit_continue_quota_exhaustion_does_not_exhaust_deposit_store_bucket(): void
    {
        $user = User::factory()->create();
        $deposit = Deposit::create([
            'merchant_ref' => 'DEP-LIM-2',
            'user_id' => $user->id,
            'environment' => 'mock',
            'method' => 'QRIS',
            'amount' => 10000,
            'fee' => 0,
            'status' => 'unpaid',
            'expired_at' => now()->addHour(),
        ]);

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)->get("/deposit/{$deposit->id}/lanjutkan");
        }

        $this->actingAs($user)->get("/deposit/{$deposit->id}/lanjutkan")->assertTooManyRequests();

        $this->assertNotSame(429, $this->actingAs($user)->post('/deposit', [
            'method' => 'QRIS',
            'amount' => 10000,
        ])->getStatusCode());
    }

    public function test_favorite_and_order_have_independent_429_limits(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (['/favorit' => 90, '/order' => 30] as $path => $limit) {
            for ($i = 0; $i < $limit; $i++) {
                $this->postJson($path)->assertUnprocessable();
            }
            $this->postJson($path)->assertTooManyRequests();
        }
    }

    public function test_contact_and_newsletter_limiters_are_independent_and_preserve_limits(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/kontak', []);
        }

        $this->post('/kontak', [])->assertTooManyRequests();
        $this->assertNotSame(429, $this->post('/newsletter', [])->getStatusCode());
    }

    public function test_all_admin_action_group_routes_retain_admin_actions_30_per_minute_limiter(): void
    {
        /** @var Router $router */
        $router = app('router');
        $adminActionRoutes = [
            'admin.balance',
            'admin.members.update',
            'admin.transactions.update',
            'admin.deposits.update',
            'admin.products.save',
            'admin.sellers.restore',
            'admin.sellers.save',
            'admin.categories.save',
            'admin.report',
            'admin.configure',
            'admin.company',
            'admin.moderate',
        ];

        foreach ($adminActionRoutes as $name) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, "Route {$name} tidak ditemukan.");
            $this->assertContains('throttle:30,1,admin-actions', $route->gatherMiddleware(), "Route {$name} harus memakai throttle:30,1,admin-actions.");
        }
    }
}
