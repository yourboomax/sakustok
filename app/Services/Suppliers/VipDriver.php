<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use App\Services\TradingMode;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * VIP Payment sebagai pelengkap Digiflazz.
 *
 * VIP tidak menerima referensi SakuStok dan tidak mengenali pesanan ulang. Satu upaya memanggil
 * endpoint order paling banyak sekali. Sesudah itu status hanya dibaca memakai trxid milik VIP.
 * Webhook akun bersama tetap milik Omnisaku, jadi SakuStok tidak menerima callback VIP.
 *
 * Kode disimpan sebagai "game:KODE" atau "prepaid:KODE" karena kedua endpoint memakai daftar terpisah.
 */
final class VipDriver implements GuardedDriver, TracksOrders
{
    use GuardsSend;

    private const ENDPOINTS = ['game' => 'game-feature', 'prepaid' => 'prepaid'];

    private const TIERS = ['special', 'premium', 'basic'];

    private const WAITING = ['waiting', 'pending', 'processing', 'in progress', 'in_progress', 'inprogress'];

    private const SUCCESS = ['success', 'completed'];

    private const FAILED = ['error', 'failed', 'canceled', 'cancelled'];

    /** Penolakan ini dapat berarti transaksi serupa sudah ada, jadi bukan bukti gagal. */
    private const AMBIGUOUS = '/duplikat|duplicate|sudah (?:ada|diproses|terkirim)|already (?:exists|processed)|timeout|unknown/i';

    /** Layanan yang meminta kata sandi pelanggan tidak pernah masuk katalog. */
    private const LOGIN = '/via\s*login|vilog|joki|password|kata\s*sandi/i';

    public static function configured(): bool
    {
        return filled(config('partners.vip.id')) && filled(config('partners.vip.key'));
    }

    public static function enabled(): bool
    {
        return config('partners.vip.enabled') === true && self::configured()
            && (TradingMode::current() === 'live' || app()->runningUnitTests());
    }

    public function transact(array $request): array
    {
        return $this->order($request);
    }

    public function sendGuarded(array $request, int $orderId, DigiflazzSendLock $lock, Closure $allowed): ?array
    {
        return $this->guarded($orderId, $lock, $allowed, fn (Closure $configure) => $this->order($request, $configure));
    }

    private function order(array $request, ?Closure $configure = null): array
    {
        if (! self::enabled() || ! $this->sameAccount($request)) {
            throw new H2hException('99', 'Jalur VIP Payment belum siap.', 503);
        }
        [$kind, $code] = self::code($request['buyer_sku_code']);
        $payload = ['type' => 'order', 'service' => $code, 'data_no' => $request['destination']];
        if ($kind === 'game' && filled($request['zone'] ?? null)) {
            $payload['data_zone'] = $request['zone'];
        }
        $reply = $this->call(self::ENDPOINTS[$kind], $payload, configure: $configure);
        if (isset($reply['error'])) {
            return $reply;
        }
        $data = is_array($reply['data']) ? $reply['data'] : [];
        if ($reply['result']) {
            return $this->canonical($request, $data);
        }
        // Penolakan pasti selalu beralasan dan tidak membawa ID transaksi.
        if ($reply['message'] === null || filled($data['trxid'] ?? null) || preg_match(self::AMBIGUOUS, $reply['message'])) {
            return ['error' => 'invalid_response'];
        }

        return [...self::identity($request), 'status' => 'Gagal', 'rc' => '02', 'provider_note' => $reply['message']];
    }

    public function status(array $request, array $accepted): array
    {
        $trxid = $accepted['provider_ref'] ?? null;
        if (! self::configured() || ! is_string($trxid) || $trxid === '' || ! $this->sameAccount($request)) {
            return ['error' => 'invalid_response'];
        }
        $reply = $this->call(self::ENDPOINTS[self::code($request['buyer_sku_code'])[0]], ['type' => 'status', 'trxid' => $trxid]);
        // Jawaban "tidak ditemukan" tidak menjelaskan pesanan yang sudah diterima.
        if (isset($reply['error']) || ! $reply['result'] || ! is_array($reply['data'])) {
            return ['error' => isset($reply['error']) ? $reply['error'] : 'invalid_response'];
        }
        $row = array_is_list($reply['data']) ? (count($reply['data']) === 1 ? $reply['data'][0] : null) : $reply['data'];

        // Harga yang sudah dikonfirmasi saat pesanan diterima tetap berlaku bila status tidak mengulangnya.
        return is_array($row) ? $this->canonical($request, [...$row, 'price' => $row['price'] ?? $accepted['price'] ?? null], $trxid)
            : ['error' => 'invalid_response'];
    }

    public function pricelist(): array
    {
        $tier = $this->tier();
        $rows = [];
        $repeated = [];
        foreach (self::ENDPOINTS as $kind => $endpoint) {
            $reply = $this->call($endpoint, ['type' => 'services'], timeout: 45);
            // Satu daftar yang gagal membatalkan semuanya, agar daftar lain tidak dianggap hilang.
            if (isset($reply['error'])) {
                return $reply;
            }
            if (! $reply['result'] || ! is_array($reply['data'])) {
                throw new H2hException('99', 'VIP Payment menolak permintaan katalog. Periksa API ID, API key dan IP server.');
            }
            foreach ($reply['data'] as $item) {
                $row = is_array($item) ? $this->offer($kind, $item, $tier) : null;
                if ($row === null) {
                    continue;
                }
                $identity = mb_strtolower($row['buyer_sku_code']);
                // Kode ganda tidak menunjuk satu paket yang pasti. Buang semuanya, jangan memilih salah satu.
                isset($rows[$identity]) ? $repeated[$identity] = true : $rows[$identity] = $row;
            }
        }

        return array_values(array_diff_key($rows, $repeated));
    }

    public function balance(): ?int
    {
        $reply = $this->call('profile', []);
        $amount = is_array($reply['data'] ?? null) ? ($reply['data']['balance'] ?? null) : null;

        $valid = (is_int($amount) && $amount >= 0) || (is_string($amount) && ctype_digit($amount));

        return $valid ? (int) $amount : null;
    }

    /** Cek nama tidak membuat transaksi. Null berarti VIP menjawab bahwa akunnya tidak ditemukan. */
    public function nickname(string $game, string $target, ?string $zone): ?string
    {
        $reply = $this->call('game-feature', ['type' => 'get-nickname', 'code' => $game, 'target' => $target,
            'additional_target' => (string) $zone]);
        if (isset($reply['error'])) {
            throw new H2hException('22', 'Cek nama sedang tidak tersedia. Coba lagi nanti.', 503);
        }
        $name = $reply['result'] ? $reply['data'] : null;

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 100) : null;
    }

    private function offer(string $kind, array $item, string $tier): ?array
    {
        $code = $item['code'] ?? null;
        $name = $item['name'] ?? null;
        $brand = $item[$kind === 'game' ? 'game' : 'brand'] ?? null;
        $group = $kind === 'game' ? 'Games' : ($item['type'] ?? null);
        $price = is_array($item['price'] ?? null) ? ($item['price'][$tier] ?? $item['price']['basic'] ?? null) : null;
        foreach ([$code, $name, $brand, $group] as $text) {
            if (! is_string($text) || trim($text) === '' || mb_strlen($text) > 100) {
                return null;
            }
        }
        if ((! is_int($price) && ! (is_string($price) && ctype_digit($price))) || (int) $price <= 0
            || preg_match(self::LOGIN, $brand.' '.$name)) {
            return null;
        }

        return [
            'buyer_sku_code' => $kind.':'.trim($code), 'product_name' => trim($name), 'brand' => trim($brand),
            'category' => trim($group), 'seller_name' => SupplierRegistry::LABELS[SupplierRegistry::VIP], 'price' => (int) $price,
            'buyer_product_status' => true, 'seller_product_status' => ($item['status'] ?? null) === 'available',
            'unlimited_stock' => true,
        ];
    }

    /** Level yang tidak terbaca memakai harga Basic, yaitu modal tertinggi, agar tidak menjual rugi. */
    private function tier(): string
    {
        $configured = strtolower(trim((string) config('partners.vip.tier')));
        if (in_array($configured, self::TIERS, true)) {
            return $configured;
        }
        $profile = $this->call('profile', [])['data'] ?? null;
        foreach (['level', 'membership', 'role', 'tier', 'type'] as $field) {
            $level = is_array($profile) && is_string($profile[$field] ?? null) ? strtolower($profile[$field]) : '';
            foreach (self::TIERS as $tier) {
                if (str_contains($level, $tier)) {
                    return $tier;
                }
            }
        }

        return 'basic';
    }

    /**
     * Bentuk bukti yang sama untuk semua pemasok. VIP tidak mengembalikan referensi SakuStok, jadi
     * identitas berasal dari permintaan yang dijawab, dan status lanjutan wajib membawa trxid yang sama.
     */
    private function canonical(array $request, array $row, ?string $expected = null): array
    {
        $trxid = $row['trxid'] ?? null;
        $trxid = is_int($trxid) ? (string) $trxid : $trxid;
        if (! is_string($trxid) || $trxid === '0' || ! preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $trxid) || ($expected !== null && $trxid !== $expected)) {
            return ['error' => 'invalid_response'];
        }
        $state = is_string($row['status'] ?? null) ? strtolower(trim($row['status'])) : '';
        [$status, $rc] = match (true) {
            in_array($state, self::SUCCESS, true) => ['Sukses', '00'],
            in_array($state, self::FAILED, true) => ['Gagal', '02'],
            in_array($state, self::WAITING, true) => ['Pending', '03'],
            default => ['Pending', '99'],
        };
        $text = fn (string $field) => is_scalar($row[$field] ?? null) && trim((string) $row[$field]) !== '' ? trim((string) $row[$field]) : null;
        $note = $text('note');

        // Banyak top up game tidak mempunyai SN. Biarkan kosong, jangan isi dengan referensi buatan sendiri.
        return array_filter([
            ...self::identity($request), 'status' => $status, 'rc' => $rc, 'provider_ref' => $trxid,
            'provider_status' => mb_substr($state, 0, 40), 'provider_note' => $note, 'price' => $row['price'] ?? null,
            'sn' => $status === 'Sukses' ? ($text('sn') ?? $note) : null,
        ], fn ($value) => $value !== null);
    }

    private static function identity(array $request): array
    {
        return array_intersect_key($request, array_flip(['ref_id', 'customer_no', 'buyer_sku_code']));
    }

    /** @return array{0: string, 1: string} */
    private static function code(string $code): array
    {
        [$kind, $service] = array_pad(explode(':', $code, 2), 2, '');
        if (! isset(self::ENDPOINTS[$kind]) || $service === '') {
            throw new H2hException('99', 'Kode VIP Payment tidak dikenal.', 503);
        }

        return [$kind, $service];
    }

    private function sameAccount(array $request): bool
    {
        return hash_equals(SupplierRegistry::account(SupplierRegistry::VIP), (string) ($request['account'] ?? ''));
    }

    /** @return array{result: bool, data: mixed, message: ?string}|array{error: string} */
    private function call(string $endpoint, array $payload, int $timeout = 12, ?Closure $configure = null): array
    {
        $id = (string) config('partners.vip.id');
        $key = (string) config('partners.vip.key');
        if ($id === '' || $key === '') {
            throw new H2hException('99', 'Kredensial VIP Payment belum lengkap.', 503);
        }
        try {
            $client = Http::asForm()->withoutRedirecting()->connectTimeout(3)->timeout($timeout)
                // Whitelist VIP memakai alamat IPv4 server.
                ->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]]);
            if ($configure) {
                $configure($client);
            }
            $response = $client->post('https://vip-reseller.co.id/api/'.$endpoint, [...$payload, 'key' => $key, 'sign' => md5($id.$key)]);
        } catch (ConnectionException) {
            return ['error' => 'network'];
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ! is_bool($body['result'] ?? null)) {
            return ['error' => 'invalid_response'];
        }
        $message = $body['message'] ?? null;

        return ['result' => $body['result'], 'data' => $body['data'] ?? null,
            'message' => is_string($message) && trim($message) !== '' ? mb_substr(trim($message), 0, 255) : null];
    }
}
