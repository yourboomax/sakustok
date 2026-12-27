<?php

namespace App\Services\Deposits;

use App\Models\Deposit;
use App\Models\User;
use App\Services\H2hException;
use App\Services\IntegrityKey;
use App\Services\TradingMode;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

final class BinancePay
{
    public const METHOD = 'BINANCE';

    public const NAME = 'Binance Pay USDT';

    public const MINIMUM = 500000;

    private const TTL = 300;

    /** Tidak ada wildcard. Pengelola memeriksa kelayakan akun dan yurisdiksi sebelum memberi akses. */
    public static function configured(): bool
    {
        $id = trim((string) config('binance.pay_id'));
        $name = trim((string) config('binance.account'));

        return config('binance.enabled') === true
            && preg_match('/\A[1-9]\d*(?:\s*,\s*[1-9]\d*)*\z/', trim((string) config('binance.members'))) === 1
            && preg_match('/\A[a-zA-Z0-9]{4,40}\z/', $id) === 1 && $name !== '' && mb_strlen($name) <= 80
            && ! preg_match('/[\x00-\x1F\x7F]/', $name);
    }

    private static function eligible(User $member): bool
    {
        return self::configured() && ($member->role ?? 'member') === 'member' && ! $member->isFrozen()
            && $member->hasVerifiedEmail()
            && in_array((string) $member->id, array_map('trim', explode(',', (string) config('binance.members'))), true);
    }

    /** Kanal manual tidak ditutup ketika seluruh metode TriPay dijeda. Saklar pusat tetap berlaku. */
    public static function accepting(): bool
    {
        return self::configured() && (BinanceSettings::options()['paused'] ?? true) === false
            && TradingMode::depositProcessingEnabled();
    }

    public static function allowed(User $member): bool
    {
        return self::eligible($member) && (BinanceSettings::options()['paused'] ?? true) === false;
    }

    private static function destination(User $member, int $amount, bool $lock = false): array
    {
        $rules = BinanceSettings::options($lock);
        if (! self::eligible($member) || ! $rules || $rules['paused']) {
            throw new H2hException('23', 'Metode pembayaran belum tersedia untuk akun ini.', 403);
        }
        if ($amount < self::MINIMUM || $amount > 10000000) {
            throw new H2hException('23', 'Nominal Binance Pay mulai Rp500.000 hingga Rp10.000.000.');
        }

        return [
            'id' => trim((string) config('binance.pay_id')), 'name' => trim((string) config('binance.account')),
            'minutes' => $rules['minutes'], 'bps' => $rules['bps'],
        ];
    }

    /** Tidak ada biaya kanal, potongan rupiah, atau kode unik pada pembayaran manual ini. */
    public static function preview(User $member, string $mode, int $amount): array
    {
        $settings = self::destination($member, $amount);
        $market = app(BinanceRate::class)->current();
        $cents = BinanceRate::cents($amount, $market['rate'], $settings['bps']);
        $at = now()->timestamp;
        $ttl = min(self::TTL, $market['at'] + BinanceRate::MAX_AGE - $at);
        if ($ttl <= 0) {
            throw new H2hException('23', 'Kurs sudah berubah. Periksa kembali rincian deposit.', 409);
        }
        $quote = [
            'purpose' => 'binance.manual.v1', 'member' => $member->id, 'id' => (string) Str::uuid(),
            'mode' => $mode, 'amount' => $amount, 'settings' => $settings, 'market' => $market,
            'at' => $at, 'cents' => $cents,
        ];

        return [
            'method' => self::METHOD, 'label' => self::NAME, 'credit' => $amount, 'total' => $amount,
            'nominal' => $amount, 'channel' => 0, 'admin' => 0, 'percent' => '0', 'deduction' => 0, 'unique' => 0,
            'quote' => self::encrypt($quote), 'valid_for' => $ttl,
            'until' => now()->setTimestamp($at + $ttl)->timezone('Asia/Jakarta')->format('H:i:s').' WIB',
            'conversion' => BinanceRate::summary($amount, $cents) + ['minutes' => $settings['minutes']],
        ];
    }

    /** Dipanggil sesudah penguncian member, kuota, dan saklar deposit. */
    public static function create(User $member, string $mode, int $amount, ?string $token): Deposit
    {
        $settings = self::destination($member, $amount, lock: true);
        $quote = self::decrypt($token);
        $now = now();
        if (($quote['purpose'] ?? null) !== 'binance.manual.v1' || ($quote['member'] ?? null) !== $member->id
            || ($quote['mode'] ?? null) !== $mode || ($quote['amount'] ?? null) !== $amount
            || ! Str::isUuid($quote['id'] ?? '') || ($quote['settings'] ?? null) !== $settings
            || ! is_int($quote['at'] ?? null) || $quote['at'] > $now->timestamp || $quote['at'] <= $now->timestamp - self::TTL
            || ! is_array($quote['market'] ?? null) || ! BinanceRate::valid($quote['market'])
            || ($quote['cents'] ?? null) !== BinanceRate::cents($amount, $quote['market']['rate'], $settings['bps'])) {
            throw new H2hException('23', 'Kurs, akun penerima, atau nominal berubah. Periksa kembali rincian.', 409);
        }

        $bill = Deposit::create([
            'merchant_ref' => 'BNP'.Str::ulid(), 'user_id' => $member->id, 'environment' => $mode,
            'method' => self::METHOD, 'amount' => $amount, 'fee' => 0, 'status' => 'unpaid',
            'quote_id' => $quote['id'], 'payment_data' => $token, 'terms_accepted_at' => $now,
            'created_at' => $now, 'expired_at' => $now->copy()->addMinutes($settings['minutes']),
        ]);
        $bill->invoice_mac = IntegrityKey::mac('binance.invoice', self::fields($bill));
        $bill->save();

        return $bill;
    }

    private static function fields(Deposit $bill): array
    {
        return [$bill->id, (int) $bill->user_id, $bill->method, $bill->merchant_ref, $bill->environment,
            $bill->amount, $bill->quote_id, $bill->terms_accepted_at?->timestamp, $bill->created_at?->timestamp,
            $bill->expired_at?->timestamp, $bill->payment_data];
    }

    /** Laik dibaca kembali meski harga pasar sudah berubah. Tidak pernah memberikan kurs dasar ke browser. */
    public static function invoice(Deposit $bill): ?array
    {
        if ($bill->method !== self::METHOD || $bill->gateway_ref !== null || $bill->checkout_url !== null
            || $bill->fee !== 0 || $bill->admin_fee !== 0 || $bill->merchant_fee !== 0 || $bill->unique_code !== 0
            || $bill->deduction_bps !== 0 || $bill->deduction !== 0 || $bill->reserved_total !== null
            || ! IntegrityKey::verify('binance.invoice', self::fields($bill), $bill->invoice_mac)) {
            return null;
        }
        $quote = self::decrypt($bill->payment_data);
        if (($quote['purpose'] ?? null) !== 'binance.manual.v1' || $quote['id'] !== $bill->quote_id
            || $quote['amount'] !== $bill->amount || $quote['mode'] !== $bill->environment || $quote['member'] !== (int) $bill->user_id) {
            return null;
        }

        return BinanceRate::summary($bill->amount, $quote['cents']) + [
            'payId' => $quote['settings']['id'], 'account' => $quote['settings']['name'],
            'minutes' => $quote['settings']['minutes'],
        ];
    }

    public static function canPay(User $member, Deposit $bill): bool
    {
        if (! self::eligible($member) || $bill->user_id !== $member->id || $bill->environment !== TradingMode::current()
            || $bill->status !== 'unpaid' || $bill->needs_review || $bill->manual_submitted_at || $bill->expired_at->lte(now())) {
            return false;
        }
        $details = self::invoice($bill);

        return $details && $details['payId'] === trim((string) config('binance.pay_id'))
            && $details['account'] === trim((string) config('binance.account'));
    }

    public static function encrypt(array $data): string
    {
        return Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public static function decrypt(?string $token): ?array
    {
        if (! $token) {
            return null;
        }
        try {
            $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);

            return is_array($data) ? $data : null;
        } catch (DecryptException|JsonException) {
            return null;
        }
    }
}
