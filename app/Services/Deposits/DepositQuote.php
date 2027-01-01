<?php

namespace App\Services\Deposits;

use App\Models\User;
use App\Services\H2hException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

final class DepositQuote
{
    private const PURPOSE = 'deposit-review-v1';

    private const TTL = 300;

    public static function issue(User $member, string $environment, string $method, DepositAmounts $amounts): array
    {
        $timestamp = now()->timestamp;
        $phone = TripayChannels::phone($member, $method);
        $cashier = TripayChannels::cashier($method);
        $details = [
            'phone' => $phone, 'cashier' => $cashier,
            'purpose' => self::PURPOSE, 'id' => (string) Str::uuid(), 'user' => $member->id,
            'environment' => $environment, 'merchant' => config('h2h.tripay.merchant'),
            'method' => $method, 'time' => $timestamp, 'amounts' => (array) $amounts,
        ];

        return [
            ...($phone !== null ? ['phone_hint' => '08•• •••• '.substr($phone, -4)] : []),
            ...($cashier ? ['cashier' => $cashier, 'cash_total' => $amounts->total() + $cashier] : []),
            ...$amounts->memberSummary(), 'method' => $method, 'label' => DepositMethods::configured()[$method],
            'quote' => Crypt::encryptString(json_encode($details, JSON_THROW_ON_ERROR)),
            'valid_for' => self::TTL, 'until' => now()->setTimestamp($timestamp + self::TTL)->timezone('Asia/Jakarta')->format('H:i:s').' WIB',
        ];
    }

    /** Validasikan lagi setelah mengunci akun, saklar dan tarif. Abaikan semua angka dari browser selain nominal. */
    public static function accept(string $token, User $user, string $environment, string $method, int $nominal, DepositTariff $tariff): array
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $data = null;
        }
        $amounts = $data['amounts'] ?? null;
        $now = now()->timestamp;
        if (($data['purpose'] ?? null) !== self::PURPOSE || ! Str::isUuid($data['id'] ?? '')
            || ($data['user'] ?? null) !== $user->id || ($data['environment'] ?? null) !== $environment
            || ($data['merchant'] ?? null) !== config('h2h.tripay.merchant') || ($data['method'] ?? null) !== $method
            || ($data['phone'] ?? null) !== TripayChannels::phone($user, $method)
            || ($data['cashier'] ?? 0) !== TripayChannels::cashier($method)
            || ! is_int($data['time'] ?? null) || $data['time'] > $now || $data['time'] <= $now - self::TTL
            || ! is_int($amounts['customer'] ?? null) || ! is_int($amounts['merchant'] ?? null)
            || ! is_int($amounts['unique'] ?? null)) {
            throw new H2hException('23', 'Rincian tidak cocok atau sudah kedaluwarsa. Periksa kembali sebelum membayar.', 409);
        }
        $current = DepositAmounts::quote($tariff, $method, $nominal, $amounts['customer'], $amounts['merchant'], $amounts['unique']);
        if ((array) $current !== $amounts) {
            throw new H2hException('23', 'Nominal atau tarif berubah. Periksa kembali rincian deposit.', 409);
        }

        return ['quote_id' => $data['id'], 'terms_accepted_at' => now(), ...$current->columns()];
    }
}
