<?php

namespace Tests;

use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\Deposits\DepositAmounts;
use App\Services\Deposits\DepositQuote;
use App\Services\Deposits\DepositTariff;
use App\Services\TradingMode;
use App\Services\TwoFactorService;
use App\Services\WalletService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /** QR simulasi Rp50.000 tanpa rekening. CRC dihitung terpisah dari validator aplikasi. */
    protected const QRIS_50000 = '00020101021253033605405500005802ID6304AE00';

    /**
     * Sesi uji dianggap sudah melewati kode 2FA. Middleware tetap memeriksa bahwa akun admin
     * memiliki 2FA aktif. Alur kode yang sebenarnya diuji di AdminTwoFactorTest.
     */
    protected function journalFixture(string $event, \Closure $change): void
    {
        // Hanya untuk fixture anomali historis dalam DB tes. DDL MySQL memerlukan koneksi terpisah
        // dari transaksi RefreshDatabase. Gunakan data awal yang berbeda bila transaksi aktif.
        $this->assertTrue(app()->environment('testing'));
        $this->assertContains($event, ['update', 'delete']);
        $name = 'balance_mutations_guard_'.$event;
        $sqlite = DB::getDriverName() === 'sqlite';
        $sql = $sqlite ? DB::table('sqlite_master')->where('name', $name)->value('sql')
            : (array) DB::selectOne("SHOW CREATE TRIGGER {$name}");
        DB::unprepared("DROP TRIGGER {$name}");
        try {
            $change();
        } finally {
            DB::unprepared($sqlite ? $sql : $sql['SQL Original Statement']);
        }
    }

    public function actingAs(UserContract $user, $guard = null)
    {
        parent::actingAs($user, $guard);
        if ($user instanceof User && $user->hasTwoFactor()) {
            $this->withSession([RequireAdminTwoFactor::SESSION_KEY => RequireAdminTwoFactor::proof($user)]);
        }

        return $this;
    }

    /**
     * Kode autentikator yang masih dapat dipakai untuk admin buatan factory. Langkah terakhir dihapus,
     * setara dengan menunggu 30 detik. Uji pemakaian ulang kode tidak memakai pembantu ini.
     */
    protected function otp(User $user): string
    {
        User::query()->toBase()->where('id', $user->id)->update(['two_factor_last_step' => null]);

        return app(TwoFactorService::class)->code(UserFactory::OTP_SECRET, intdiv(now()->getTimestamp(), 30));
    }

    /**
     * Aktifkan deposit secara eksplisit seperti yang dilakukan admin, untuk tes alur deposit.
     * Tanpa ini deposit tetap mati (bawaan aman), meskipun mode dan kredensial sudah siap.
     */
    protected function activateDeposits(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'deposits_activation'], ['value' => 'on']);
    }

    /** Formulir member harus mengonfirmasi rincian yang baru diterbitkan sebelum membuat tagihan. */
    protected function confirmDeposit(array $input): TestResponse
    {
        $quote = $this->postJson(route('deposits.preview'), $input)->assertOk()->json('quote');
        $this->assertIsString($quote);

        return $this->post(route('deposits.store'), [...$input, 'quote' => $quote, 'terms' => '1']);
    }

    /** Uji reservasi dan callback terpisah dari koneksi kalkulator biaya TriPay. */
    protected function reviewedDeposit(User $member): array
    {
        $amounts = DepositAmounts::quote(DepositTariff::current(), 'QRIS', 50000, 0, 0, 0);
        $quote = DepositQuote::issue($member, TradingMode::current(), 'QRIS', $amounts);

        return ['method' => 'QRIS', 'amount' => 50000, 'terms' => '1', 'quote' => $quote['quote']];
    }

    /** Buat tagihan deposit langsung di basis data tanpa alur aktivasi. */
    protected function makeDeposit(array $attributes): Deposit
    {
        return Deposit::create(array_merge([
            'environment' => TradingMode::guard(), 'method' => 'QRIS', 'amount' => 50000,
            'fee' => 0, 'status' => 'unpaid', 'expired_at' => now()->addHour(),
        ], $attributes));
    }

    /** Ajukan persetujuan dengan kode autentikator yang sah. */
    protected function propose(User $maker, string $type, int $targetId, array $input = [], string $reason = 'Diajukan setelah pemeriksaan', ?string $requestId = null): int
    {
        return app(ApprovalService::class)->propose($maker, $type, $targetId, $input, $reason, $requestId ?? (string) Str::uuid(), $this->otp($maker));
    }

    protected function approve(User $checker, int $id, string $reason = 'Diperiksa admin kedua', ?string $decisionId = null, array $check = []): string
    {
        return app(ApprovalService::class)->approve($checker, $id, $decisionId ?? (string) Str::uuid(), $reason, $this->otp($checker), $check);
    }

    protected function reject(User $checker, int $id, string $reason = 'Ditolak admin kedua', ?string $decisionId = null): string
    {
        return app(ApprovalService::class)->reject($checker, $id, $decisionId ?? (string) Str::uuid(), $reason, $this->otp($checker));
    }

    /** Finalisasi gagal dan refund otomatis untuk pesanan yang belum pernah dikirim ke pemasok. */
    protected function failAndRefund(Transaction $order): bool
    {
        return app(WalletService::class)->failAndRefund($order, [
            'message' => 'Transaksi gagal.', 'cost' => $order->cost, 'needs_review' => false, 'finalized_at' => now(),
        ]);
    }

    /**
     * Koreksi saldo lewat jalur produksi: diajukan $maker, disetujui admin kedua yang berbeda.
     * WalletService::adjust() menolak pemanggilan tanpa persetujuan dua admin.
     */
    protected function approvedAdjust(User $maker, User $member, int $amount, string $reason): ?User
    {
        $approvals = app(ApprovalService::class);
        $id = $approvals->propose($maker, 'balance.adjust', $member->id, ['amount' => $amount], $reason, (string) Str::uuid(), $this->otp($maker));
        $checker = User::factory()->create(['role' => 'admin']);
        $approvals->approve($checker, $id, (string) Str::uuid(), 'Disetujui pemeriksa uji', $this->otp($checker));

        return $checker;
    }

    /** Ajukan tindakan transaksi dua admin lewat HTTP sebagai $maker (kata sandi bawaan factory). */
    protected function proposeTransactionAction(User $maker, int $orderId, string $type, string $password = 'password'): TestResponse
    {
        return $this->actingAs($maker)->post(route('admin.approvals.store', $orderId), [
            'type' => $type, 'reason' => 'Diajukan setelah pemeriksaan', 'request_id' => (string) Str::uuid(), 'password' => $password,
            'otp' => $this->otp($maker),
        ]);
    }

    /** Setujui pengajuan terakhir yang menunggu, lewat HTTP, sebagai admin kedua. */
    protected function approvePendingAs(User $checker, string $password = 'password'): TestResponse
    {
        $id = DB::table('approval_requests')->where('status', 'pending')->latest('id')->value('id');

        return $this->actingAs($checker)->post(route('admin.approvals.decide', $id), [
            'decision' => 'approve', 'reason' => 'Diperiksa admin kedua', 'decision_request_id' => (string) Str::uuid(), 'password' => $password,
            'otp' => $this->otp($checker),
        ]);
    }

    /** Jumlah produk yang tampil di katalog publik untuk satu layanan (brand). */
    protected function publicCatalogTotal(string $brand): int
    {
        $catalog = $this->get('/produk')->assertOk()->viewData('catalog');

        return (int) collect($catalog)->flatten(1)->firstWhere('brand', $brand)?->total;
    }
}
