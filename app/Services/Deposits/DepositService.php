<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Models\User;
use App\Services\ActiveAccount;
use App\Services\AdminNotifications;
use App\Services\AdminOperations;
use App\Services\H2hException;
use App\Services\TradingMode;
use App\Services\WalletService;
use App\Support\DepositExpiry;
use App\Support\DepositQuota;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DepositService
{
    public const MAX_RECONCILE_CHECKS = 15;

    public function __construct(private WalletService $wallet, private TripayDriver $tripay) {}

    private function environment(): string
    {
        $environment = TradingMode::guard();
        if (($environment !== 'live' && ! app()->runningUnitTests()) || ($environment === 'live') !== (config('h2h.tripay.live') === true)) {
            throw new H2hException('99', 'Mode pembayaran tidak sesuai.', 503);
        }

        return $environment;
    }

    private function availableEnvironment(User $user): string
    {
        if (! $user->hasVerifiedEmail() || $user->isFrozen() || ($user->role ?? 'member') !== 'member') {
            throw new H2hException('13', 'Akun belum dapat mengisi saldo.', 403);
        }
        if (! TradingMode::depositProcessingEnabled()) {
            throw new H2hException('99', 'Deposit belum tersedia.', 503);
        }

        return $this->environment();
    }

    public function preview(User $user, array $input): array
    {
        $environment = $this->availableEnvironment($user);
        $method = $input['method'];
        $nominal = (int) $input['amount'];
        if ($method === BinancePay::METHOD) {
            $this->verifyQuota($user);
            $this->verifyNominal($nominal);

            return BinancePay::preview($user, $environment, $nominal);
        }
        if (! isset(DepositMethods::active()[$method])) {
            throw new H2hException('23', 'Pilih metode pembayaran yang tersedia.');
        }
        $this->verifyQuota($user);
        $this->verifyNominal($nominal);
        $tariff = DepositTariff::current();
        if ($nominal + $tariff->admin > 10_000_000) {
            throw new H2hException('23', 'Total pembayaran melebihi Rp10.000.000. Kurangi nominal deposit.');
        }
        $unique = $tariff->unique ? app(DepositCode::class)->choose($environment, $method, $nominal + $tariff->admin) : 0;
        app(TripayChannels::class)->check($method, $nominal + $tariff->admin + $unique);
        $fees = $environment === 'mock' ? ['customer' => 0, 'merchant' => 0]
            : $this->tripay->fees($method, $nominal + $tariff->admin + $unique);
        $amounts = DepositAmounts::quote($tariff, $method, $nominal, $fees['customer'], $fees['merchant'], $unique);

        return DepositQuote::issue($user, $environment, $method, $amounts);
    }

    private function confirmTerms(array $input): void
    {
        if (! in_array($input['terms'] ?? null, ['yes', 'on', 1, '1', true, 'true'], true)) {
            throw new H2hException('23', 'Setujui rincian dan ketentuan deposit terlebih dahulu.');
        }
    }

    private function verifyNominal(int $nominal): void
    {
        if ($nominal < max(1, app(AdminOperations::class)->settings()['min_deposit']) || $nominal > 10_000_000) {
            throw new H2hException('23', 'Periksa nominal deposit dan batas pembayaran.');
        }
    }

    /** Hubungi TriPay di luar transaksi. Data konfirmasi diperiksa ulang di bawah kunci akun. */
    private function checkChannel(User $user, array $input, string $environment): void
    {
        $method = $input['method'] ?? null;
        if (! TripayChannels::enabled() || $method === BinancePay::METHOD) {
            return;
        }
        $this->confirmTerms($input);
        if (! is_string($method) || ! isset(DepositMethods::active()[$method]) || ! is_string($input['quote'] ?? null)) {
            throw new H2hException('23', 'Periksa kembali metode dan biaya deposit.', 409);
        }
        $nominal = (int) ($input['amount'] ?? 0);
        $this->verifyNominal($nominal);
        $columns = DepositQuote::accept($input['quote'], $user, $environment, $method, $nominal, DepositTariff::current());
        if (Deposit::where('quote_id', $columns['quote_id'])->exists()) {
            throw new H2hException('23', 'Tagihan ini sudah dibuat. Periksa riwayat deposit sebelum membayar.', 409);
        }
        $base = $nominal + $columns['admin_fee'] + $columns['unique_code'];
        app(TripayChannels::class)->check($method, $base, refresh: true);
        $fees = $this->tripay->fees($method, $base);
        if ($fees['customer'] !== $columns['fee'] || $fees['merchant'] !== $columns['merchant_fee']) {
            throw new H2hException('23', 'Biaya kanal berubah. Periksa kembali rincian deposit.', 409);
        }
    }

    public function create(User $user, array $input): Deposit
    {
        $environment = $this->availableEnvironment($user);
        $testPayment = $environment === 'mock' && app()->runningUnitTests();
        // Tutup tagihan lewat tenggat lebih dulu, di luar transaksi, agar tetap tersimpan walau
        // pembuatan tagihan baru ditolak kuota atau gagal.
        $this->checkChannel($user, $input, $environment);
        $this->closeExpired($user);
        // Satu transaksi: kunci member, cek kuota, lalu simpan tagihan.
        // Pembuatan di gateway berjalan setelah baris tersimpan; kegagalannya menahan tagihan
        // untuk ditinjau, bukan mengembalikan kuota, karena tagihan di gateway mungkin sudah ada.
        try {
            $deposit = DB::transaction(function () use ($user, $input, $environment, $testPayment) {
                $member = $this->reserveQuota($user);
                // Urutan kunci selalu akun, saklar, lalu metode. Pelepasan kunci
                // setelah reservasi memberi batas yang jelas untuk tagihan lama.
                if (! TradingMode::depositActivated(lock: true)) {
                    throw new H2hException('99', 'Deposit belum tersedia.', 503);
                }
                // Admin bisa menonaktifkan metode setelah formulir member divalidasi.
                $method = $input['method'] ?? null;
                if (! is_string($method) || ($method !== BinancePay::METHOD && ! isset(DepositMethods::active(lock: true)[$method]))) {
                    throw new H2hException('23', 'Pilih metode pembayaran yang tersedia.');
                }
                // Persetujuan tetap wajib meskipun tarif layanan nol.
                $this->confirmTerms($input);
                $token = $input['quote'] ?? null;
                if (! is_string($token) || $token === '') {
                    throw new H2hException('23', 'Periksa rincian biaya deposit terlebih dahulu.', 409);
                }
                $nominal = (int) ($input['amount'] ?? 0);
                $this->verifyNominal($nominal);
                if ($method === BinancePay::METHOD) {
                    return BinancePay::create($member, $environment, $nominal, $token);
                }
                if (TripayChannels::enabled()) {
                    $member = User::whereKey($member->id)->lockForUpdate()->firstOrFail(['id', 'email', 'whatsapp']);
                    if ($member->email !== $user->email || $member->whatsapp !== $user->whatsapp) {
                        throw new H2hException('23', 'Profil berubah. Periksa kembali rincian deposit.', 409);
                    }
                }
                $columns = DepositQuote::accept($token, $member, $environment, $method, $nominal, DepositTariff::current(lock: true));
                if (Deposit::where('quote_id', $columns['quote_id'])->exists()) {
                    throw new H2hException('23', 'Tagihan ini sudah dibuat. Periksa riwayat deposit sebelum membayar.', 409);
                }
                $createdAt = now();
                $minutes = DepositExpiry::minutes(config('h2h.tripay.expiry_minutes'));

                return Deposit::create([
                    'merchant_ref' => 'DEP'.Str::ulid(), 'user_id' => $user->id, 'environment' => $environment,
                    'method' => $input['method'], ...$columns,
                    'created_at' => $createdAt, 'expired_at' => $createdAt->copy()->addMinutes($minutes),
                    'gateway_ref' => $testPayment ? 'MOCK'.Str::ulid() : null, 'status' => 'unpaid',
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new H2hException('23', 'Tagihan atau kode pembayaran sudah digunakan. Cek riwayat lalu periksa rincian lagi.', 409);
        }
        if ($deposit->method === BinancePay::METHOD) {
            return $deposit->refresh();
        }
        if ($testPayment) {
            $amounts = DepositAmounts::stored($deposit);
            $this->callback([
                'reference' => $deposit->gateway_ref, 'merchant_ref' => $deposit->merchant_ref,
                'total_amount' => $amounts->total(), 'fee_customer' => $amounts->customer, 'amount_received' => $amounts->received(),
                'fee_merchant' => $amounts->merchant, 'total_fee' => $amounts->customer + $amounts->merchant, 'is_closed_payment' => 1,
                'payment_method_code' => $deposit->method, 'status' => 'PAID', 'paid_at' => now()->timestamp,
            ]);

            return $deposit->refresh();
        }
        try {
            $data = $this->tripay->create($deposit, $user);
        } catch (H2hException $error) {
            $deposit->update(['needs_review' => true]);
            throw $error;
        }
        $deposit->fill(['gateway_ref' => $data['reference'], 'checkout_url' => $data['checkout_url']]);
        $deposit->payment_data = DepositPayment::seal($deposit, $data);
        // Jangan sediakan tagihan baru untuk dibayar bila kode dari gateway tidak dapat diverifikasi.
        if ($deposit->payment_data === null) {
            $deposit->needs_review = true;
        }
        $deposit->invoice_mac = $this->tripay->invoiceMac($deposit);
        try {
            $deposit->save();
        } catch (UniqueConstraintViolationException) {
            Deposit::whereKey($deposit->id)->update(['needs_review' => true]);
            if ($deposit->environment === 'live') {
                AdminNotifications::publish('deposit.review', $deposit->id, $deposit->amount);
            }
            throw new H2hException('99', 'Referensi tagihan perlu diperiksa admin.', 503);
        }

        return $deposit;
    }

    /**
     * Tautan bayar ulang hanya untuk deposit yang masih menunggu pembayaran milik member ini.
     * Tagihan tidak dibuat baru; pembayaran lama tetap diverifikasi oleh callback.
     */
    public function reopen(User $user, Deposit $deposit): Deposit
    {
        if ($user->isFrozen() || ! $user->hasVerifiedEmail()) {
            throw new H2hException('13', 'Akun belum dapat mengisi saldo.', 403);
        }

        return DB::transaction(function () use ($user, $deposit) {
            // Seperti callback, kunci tagihan dulu lalu pemiliknya. Keduanya bisa berubah
            // saat menunggu jawaban gateway atau setelah route mengikat model.
            $bill = Deposit::where('user_id', $user->id)->sharedLock()->find($deposit->id);
            $member = ActiveAccount::lock($user->id);
            if (! $bill || ! $this->canReopen($member, $bill)) {
                throw new H2hException('23', 'Tagihan tidak dapat dibuka. Periksa riwayat atau hubungi admin.', 409);
            }
            if ($bill->environment !== TradingMode::guard()) {
                throw new H2hException('23', 'Tagihan ini dibuat di mode lain. Buat deposit baru.', 409);
            }

            return $bill;
        }, 3);
    }

    public function walletCheckout(User $member, Deposit $deposit): string
    {
        $bill = $this->reopen($member, $deposit);
        if ($bill->environment !== 'live' || TripayChannels::kind($bill->method) !== 'wallet'
            || DepositPayment::read($bill) === null) {
            throw new H2hException('23', 'Tautan pembayaran tidak tersedia. Periksa tagihan di riwayat.', 409);
        }

        return $bill->checkout_url;
    }

    public function canReopen(User $user, Deposit $deposit): bool
    {
        if ($deposit->method === BinancePay::METHOD) {
            return BinancePay::canPay($user, $deposit);
        }

        return $deposit->user_id === $user->id && ($user->role ?? 'member') === 'member'
            && ! $user->isFrozen() && $user->hasVerifiedEmail()
            && $deposit->status === 'unpaid' && ! $deposit->needs_review && filled($deposit->gateway_ref)
            && $deposit->expired_at->isFuture() && $deposit->environment === TradingMode::current()
            && $this->tripay->matchesInvoice($deposit)
            && str_starts_with((string) $deposit->checkout_url, 'https://tripay.co.id/');
    }

    public function callback(array $data): void
    {
        $environment = $this->environment();
        DB::transaction(function () use ($data, $environment) {
            $deposit = Deposit::where('merchant_ref', $data['merchant_ref'])->lockForUpdate()->first();
            if (! $deposit || $deposit->method === BinancePay::METHOD || $deposit->manual_submitted_at || $deposit->environment !== $environment || ! $deposit->gateway_ref
                || $deposit->gateway_ref !== $data['reference'] || $deposit->merchant_ref !== $data['merchant_ref']) {
                throw new H2hException('23', 'Referensi deposit tidak sesuai.', 409);
            }
            if (($data['is_closed_payment'] ?? null) !== 1) {
                $deposit->update(['needs_review' => true]);

                return;
            }
            $this->settle($deposit, $data);
        }, 3);
    }

    public function reconcile(Deposit $snapshot, TripayDetail $driver, bool $preview): string
    {
        if ($snapshot->method === BinancePay::METHOD || $snapshot->manual_submitted_at) {
            return 'configuration';
        }
        $evidence = $driver->read($snapshot);

        return DB::transaction(function () use ($snapshot, $driver, $evidence, $preview) {
            $row = Deposit::lockForUpdate()->findOrFail($snapshot->id);
            if (! $driver->enabled() || $row->environment !== 'live' || $row->check_count !== $snapshot->check_count) {
                return 'skipped';
            }
            $user = $row->user()->lockForUpdate()->first();
            $problem = is_string($evidence) ? $evidence : null;
            if (! $problem && (! $user || $user->isFrozen() || ! $user->hasVerifiedEmail()
                || $user->role !== 'member' || $user->email !== $evidence['customer_email'])) {
                $problem = 'account';
            }
            foreach (['user_id', 'merchant_ref', 'gateway_ref', 'amount', 'fee', 'method', 'expired_at', 'invoice_mac', 'checkout_url',
                'quote_id', 'terms_accepted_at', 'deduction', 'deduction_bps', 'merchant_fee', 'admin_fee', 'unique_code', 'payment_data'] as $field) {
                if ($row->getRawOriginal($field) !== $snapshot->getRawOriginal($field)) {
                    $problem = 'changed';
                }
            }
            if ($row->status === 'unpaid' && ($row->paid_at || DB::table('balance_mutations')
                ->where('reference_type', 'deposit')->where('reference_id', $row->id)->exists())) {
                $problem = 'ledger';
            }
            $result = $problem ?? strtolower($evidence['status']);
            if ($preview) {
                return ($problem || $row->needs_review || ($result === 'paid' && $row->expired_at->lte(now()))
                    || ($row->status !== 'unpaid' && $result !== $row->status) ? 'review-' : 'remote-').$result;
            }
            if ($row->status === 'unpaid' && $row->expired_at->lte(now())) {
                $row->update(['reserved_total' => null, 'status' => 'expired']);
            }
            if ($problem) {
                if (! in_array($problem, ['network', 'unavailable'], true) || $row->check_count >= 2) {
                    $row->needs_review = true;
                }
            } elseif ($result !== 'unpaid') {
                $this->settle($row, $evidence);
            } elseif ($row->status !== 'unpaid' && $row->status !== 'expired') {
                $row->needs_review = true;
            }
            if ($row->check_count >= self::MAX_RECONCILE_CHECKS - 1 && $row->status === 'unpaid') {
                $row->needs_review = true;
            }
            $result = ($row->needs_review ? 'review-' : '').$result;
            $row->update(['checked_at' => now(), 'check_count' => $row->check_count + 1, 'check_result' => $result]);

            return $result;
        }, 3);
    }

    private function settle(Deposit $deposit, array $data): void
    {
        $paid = $data['status'] === 'PAID';
        $time = $data['paid_at'] ?? null;
        if ($data['payment_method_code'] !== $deposit->method
            || ! DepositAmounts::stored($deposit)?->matches($data, 'total_amount')
            || ! in_array($data['status'], ['PAID', 'FAILED', 'EXPIRED'], true)
            || ($paid && (! is_int($time) || $time < $deposit->created_at->timestamp || $time > now()->timestamp))
            || (! $paid && $time !== null)) {
            $deposit->update(['needs_review' => true]);

            return;
        }
        // A matching, already posted legacy payment is a no-op, never proof for a new credit.
        if ($paid && $deposit->status === 'paid' && $deposit->invoice_mac === null && $deposit->quote_id === null
            && $deposit->paid_at?->timestamp === $time
            && DB::table('balance_mutations')->where('reference_type', 'deposit')
                ->where('reference_id', $deposit->id)->where('type', 'deposit')
                ->where('user_id', $deposit->user_id)->where('amount', $deposit->amount)->exists()) {
            return;
        }
        if (! $this->tripay->matchesInvoice($deposit)) {
            $deposit->update(['needs_review' => true]);

            return;
        }
        if ($deposit->status !== 'unpaid') {
            if (strtolower($data['status']) !== $deposit->status || ($paid && $deposit->paid_at?->timestamp !== $time)) {
                $deposit->update(['needs_review' => true]);
            }

            return;
        }
        if ($deposit->expired_at->lte(now()) || ($data['paid_at'] ?? 0) >= $deposit->expired_at->timestamp) {
            $deposit->update(['reserved_total' => null, 'status' => 'expired', 'needs_review' => $deposit->needs_review || $data['status'] === 'PAID']);

            return;
        }
        if ($data['status'] === 'PAID') {
            // Hanya saldo yang disetujui member masuk ke mutasi. Biaya merchant tidak memotong saldo.
            $user = $deposit->user()->lockForUpdate()->first();
            if ($deposit->needs_review || $deposit->paid_at || ! $user || ! $user->hasVerifiedEmail()
                || $user->isFrozen() || $user->role !== 'member'
                || DB::table('balance_mutations')->where('reference_type', 'deposit')
                    ->where('reference_id', $deposit->id)->exists()) {
                $deposit->update(['needs_review' => true]);

                return;
            }
            $deposit->update(['reserved_total' => null, 'status' => 'paid', 'paid_at' => Carbon::createFromTimestampUTC($data['paid_at'])]);
            $this->wallet->creditDeposit($deposit->user_id, $deposit->id, $deposit->amount);
        } else {
            $deposit->update(['reserved_total' => null, 'status' => strtolower($data['status'])]);
        }
    }

    /** Batas tagihan aktif per member; 0 berarti tanpa batas. */
    public function quota(): int
    {
        return DepositQuota::limit(config('h2h.tripay.max_active_invoices'));
    }

    /** Tagihan belum pasti di gateway tetap memakai slot sampai final atau jatuh tempo. */
    public function activeInvoiceCount(int $userId): int
    {
        return Deposit::where('user_id', $userId)->where('status', 'unpaid')->where(fn ($q) => $q->where('expired_at', '>', now())->orWhereNotNull('manual_submitted_at'))->count();
    }

    /** Tutup tagihan member yang sudah lewat tenggat tetapi masih tercatat belum dibayar. */
    private function closeExpired(User $user): void
    {
        Deposit::where('user_id', $user->id)->where('status', 'unpaid')->whereNull('manual_submitted_at')->where('expired_at', '<=', now())
            ->update(['reserved_total' => null, 'status' => 'expired']);
    }

    /**
     * Pastikan member masih punya kuota tagihan aktif sebelum membuat tagihan baru.
     * Bila kuota penuh, tolak dengan pesan jelas agar member menyelesaikan atau menunggu
     * tagihan lama kedaluwarsa. Dipanggil di dalam transaksi create() sehingga baris member
     * terkunci sampai tagihan baru tersimpan.
     */
    private function reserveQuota(User $user): User
    {
        // Status tetap diperiksa dan dikunci walaupun batas tagihan dinonaktifkan.
        $locked = ActiveAccount::lock($user->id, exclusive: true);
        if ($locked->role !== 'member') {
            throw new H2hException('13', 'Akun belum dapat mengisi saldo.', 403);
        }
        $this->verifyQuota($locked);

        return $locked;
    }

    private function verifyQuota(User $user): void
    {
        $quota = $this->quota();
        if ($quota === 0) {
            return;
        }
        if ($this->activeInvoiceCount($user->id) >= $quota) {
            throw new H2hException('29', 'Kuota tagihan deposit aktif penuh ('.$quota
                .'). Periksa riwayat deposit. Jika pembayaran sedang ditinjau, hubungi admin dan jangan membayar ulang.', 429);
        }
    }

    public function expire(): void
    {
        Deposit::where('status', 'unpaid')->whereNull('manual_submitted_at')->where('expired_at', '<=', now())->update(['reserved_total' => null, 'status' => 'expired']);
    }
}
