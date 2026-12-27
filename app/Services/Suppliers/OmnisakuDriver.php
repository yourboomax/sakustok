<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;
use App\Services\TradingMode;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Produk digital milik Omnisaku pada harga modal, lewat kontrak privat v1.
 *
 * Kuncinya khusus untuk jalur ini, bukan kunci Digiflazz atau VIP. Berkasnya ditulis panel owner
 * Omnisaku dan dapat diganti kapan saja, jadi dibaca ulang pada setiap permintaan.
 *
 * Omnisaku mengenali referensi SakuStok, jadi pesanan yang responsnya hilang dicari lewat status.
 *
 * Data akun pelanggan hanya dibaca oleh accounts(). Data itu tidak pernah masuk respons yang
 * disimpan sebagai bukti, log, webhook, SN atau CSV.
 *
 * Kode disimpan sebagai "ID_VARIAN:SKU" karena kontrak meminta keduanya.
 */
final class OmnisakuDriver implements GuardedDriver, TracksOrders
{
    use GuardsSend;

    // Tetap di kode, supaya salah konfigurasi tidak mengirim tanda tangan atau tujuan ke alamat lain.
    private const ORIGIN = 'https://omnisaku.com';

    private const PATH = '/api/partner/v1/digital/';

    /**
     * Kiriman ini pasti tidak membuat pesanan. Hanya bukti gagal pada kiriman pertama: sesudah kiriman
     * ulang, kiriman sebelumnya mungkin masih diproses. nonce_used sengaja tidak termasuk.
     */
    private const REJECTED = [
        400 => ['invalid_request', 'https_required'], 401 => ['invalid_signature'], 403 => ['ip_not_allowed', 'https_required'],
        422 => ['out_of_stock', 'price_changed', 'invalid_request', 'sku_mismatch', 'not_available'],
    ];

    /** Penyebab yang dapat diperbaiki operator, ditampilkan di riwayat sinkronisasi admin. */
    private const CLOSED = [
        'disabled' => 'Omnisaku belum mengaktifkan jalur produk digital. Owner mengaturnya di menu API Privat SakuStok.',
        'ip_not_allowed' => 'IP server SakuStok belum tercatat di Omnisaku. Owner mengisinya di menu API Reseller, lalu mengaktifkan ulang API Privat SakuStok.',
        'invalid_signature' => 'Omnisaku menolak kunci atau jam server. Periksa berkas kunci dan sinkronisasi waktu.',
    ];

    // Kode produk Omnisaku boleh memuat tanda hubung. Angka terakhir adalah nomor paket.
    private const SKU = '[A-Z0-9][A-Z0-9-]*-[1-9][0-9]*';

    private const ACCOUNT_FIELDS = ['username', 'password', 'code', 'notes'];

    public static function configured(): bool
    {
        return self::secret() !== null;
    }

    private static function secret(): ?string
    {
        $mode = config('partners.omnisaku.mode');
        $directory = config('partners.omnisaku.directory');
        if (! in_array($mode, ['sandbox', 'live'], true) || ! is_string($directory) || ! str_starts_with($directory, '/')) {
            return null;
        }
        $directory = rtrim($directory, '/');
        $file = $directory.'/sakustok-'.$mode.'.json';
        // Worker berumur panjang tidak boleh memakai izin berkas dari sebelum kunci diganti.
        clearstatcache();
        if (! self::isPrivate($directory, 0700) || ! self::isPrivate($file, 0600)) {
            return null;
        }
        $key = json_decode((string) @file_get_contents($file, false, null, 0, 4096), true);
        $valid = is_array($key) && ($key['partner'] ?? null) === 'sakustok' && ($key['environment'] ?? null) === $mode
            && is_string($key['secret'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $key['secret']) === 1;

        return $valid ? $key['secret'] : null;
    }

    /** Syarat yang sama dengan penulis kunci di Omnisaku: bukan symlink, milik akun ini, tidak terbaca akun lain. */
    private static function isPrivate(string $path, int $mode): bool
    {
        return ! is_link($path) && ($mode === 0700 ? is_dir($path) : is_file($path)) && (fileperms($path) & 0777) === $mode
            && (! function_exists('posix_geteuid') || fileowner($path) === posix_geteuid())
            && ! str_starts_with((string) realpath($path), (realpath(public_path()) ?: public_path()).DIRECTORY_SEPARATOR);
    }

    /** Data sandbox tidak boleh masuk katalog live, dan mode uji tidak boleh memesan barang sungguhan. */
    public static function enabled(): bool
    {
        return self::configured() && (config('partners.omnisaku.mode') === 'live') === (TradingMode::current() === 'live');
    }

    /** Tanpa izin kirim mesin transaksi, hanya data uji yang boleh dipesan. */
    public function transact(array $request): array
    {
        if (config('partners.omnisaku.mode') !== 'sandbox') {
            throw new H2hException('99', 'Pesanan nyata hanya dikirim oleh mesin transaksi.', 503);
        }

        return $this->order($request);
    }

    public function sendGuarded(array $request, int $orderId, DigiflazzSendLock $lock, Closure $allowed): ?array
    {
        $this->ensureEnabled();

        return $this->guarded($orderId, $lock, $allowed, fn (Closure $configure) => $this->order($request, $configure));
    }

    /**
     * Kirim ulang isi yang sama setelah Omnisaku menyatakan referensinya belum tercatat. Referensi yang
     * ternyata sudah masuk menghasilkan pesanan yang sama tanpa potongan kedua. Penolakan di sini bukan
     * bukti gagal, karena kiriman pertama mungkin masih diproses.
     */
    public function resendGuarded(array $request, int $orderId, DigiflazzSendLock $lock, Closure $allowed): ?array
    {
        $this->ensureEnabled();

        return $this->guarded($orderId, $lock, $allowed, fn (Closure $configure) => $this->answer($request, $this->purchase($request, $configure)));
    }

    private function ensureEnabled(): void
    {
        if (! self::enabled()) {
            throw new H2hException('99', 'Jalur produk digital belum siap.', 503);
        }
    }

    private function order(array $request, ?Closure $configure = null): array
    {
        $reply = $this->purchase($request, $configure);
        if (in_array($reply['code'] ?? null, self::REJECTED[$reply['http'] ?? 0] ?? [], true)) {
            return [...self::identity($request), 'status' => 'Gagal', 'rc' => '02', 'provider_status' => $reply['code']];
        }

        return $this->answer($request, $reply);
    }

    private function answer(array $request, array $reply): array
    {
        return isset($reply['data']) ? $this->canonical($request, $reply['data']) : ['error' => $reply['error'] ?? 'invalid_response'];
    }

    private function purchase(array $request, ?Closure $configure = null): array
    {
        if (! self::configured() || ! $this->sameAccount($request)) {
            throw new H2hException('99', 'Jalur produk digital belum siap.', 503);
        }
        [$variant, $sku] = self::code($request['buyer_sku_code']);

        return $this->call('orders', [
            'reference' => $request['ref_id'], 'variant_id' => $variant, 'sku' => $sku,
            'target' => $request['destination'], 'max_price' => $request['max_price'],
        ], $configure);
    }

    public function status(array $request, array $accepted): array
    {
        $reply = $this->read($request);
        if (($reply['http'] ?? null) === 404 && $reply['code'] === 'not_found') {
            return ['error' => 'not_found'];
        }

        return $this->answer($request, $reply);
    }

    /**
     * Data akun untuk pemilik pesanan. Pemanggil wajib memeriksa kepemilikan dan tidak menyimpan hasilnya.
     * Daftar kosong berarti produk dikirim langsung ke tujuan, misalnya undangan email.
     *
     * @return list<array{username: ?string, password: ?string, code: ?string, notes: ?string}>|null
     */
    public function accounts(array $request): ?array
    {
        $data = $this->read($request)['data'] ?? null;
        if ($data === null || ($this->canonical($request, $data)['status'] ?? null) !== 'Sukses') {
            return null;
        }
        $accounts = $data['accounts'] ?? [];
        if (! is_array($accounts) || ! array_is_list($accounts) || count($accounts) > 20) {
            return null;
        }
        $result = [];
        foreach ($accounts as $account) {
            $row = [];
            foreach (self::ACCOUNT_FIELDS as $field) {
                $value = is_array($account) ? ($account[$field] ?? null) : false;
                if ($value !== null && (! is_string($value) || mb_strlen($value) > 5000)) {
                    return null;
                }
                $row[$field] = $value;
            }
            $result[] = $row;
        }

        return $result;
    }

    public function pricelist(): array
    {
        $rows = [];
        for ($page = 1; $page <= 50; $page++) {
            $reply = $this->call('catalog', ['page' => $page, 'per_page' => 200]);
            if (isset(self::CLOSED[$reply['code'] ?? ''])) {
                throw new H2hException('99', self::CLOSED[$reply['code']]);
            }
            if (! isset($reply['data'])) {
                return ['error' => $reply['error'] ?? 'invalid_response'];
            }
            $last = $reply['meta']['last_page'] ?? null;
            if (! array_is_list($reply['data']) || ($reply['meta']['page'] ?? null) !== $page || ! is_int($last)) {
                return ['error' => 'invalid_response'];
            }
            foreach ($reply['data'] as $item) {
                $row = is_array($item) ? $this->offer($item) : null;
                if ($row === null) {
                    return ['error' => 'invalid_response'];
                }
                $rows[] = $row;
            }
            if ($page >= $last) {
                // Katalog yang berubah di antara dua halaman dapat kehilangan baris. Tunggu sinkronisasi berikutnya.
                return count($rows) === ($reply['meta']['total'] ?? null) ? $rows : ['error' => 'invalid_response'];
            }
        }

        return ['error' => 'invalid_response'];
    }

    public function balance(): ?int
    {
        return null;
    }

    private function offer(array $item): ?array
    {
        $stock = $item['stock'] ?? null;
        $cost = $item['unit_cost_idr'] ?? null;
        // Barang yang berasal dari pemasok lain atau dari SakuStok tidak boleh berputar kembali.
        if (($item['type'] ?? null) !== 'digital' || ($item['origin'] ?? null) !== 'omnisaku' || ($item['price_unit'] ?? null) !== 'per_order'
            || ! is_int($item['variant_id'] ?? null) || $item['variant_id'] < 1 || ! is_int($cost) || $cost < 1
            || ! is_string($item['sku'] ?? null) || strlen($item['sku']) > 64 || ! preg_match('/\A'.self::SKU.'\z/', $item['sku'])
            || ! is_bool($item['available'] ?? null) || ($stock !== null && (! is_int($stock) || $stock < 0))
            || ! is_string($item['product'] ?? null) || ! is_string($item['name'] ?? null)) {
            return null;
        }

        return [
            'buyer_sku_code' => $item['variant_id'].':'.$item['sku'], 'product_name' => $item['name'], 'brand' => $item['product'],
            'category' => 'Produk Digital', 'seller_name' => SupplierRegistry::LABELS[SupplierRegistry::OMNISAKU], 'price' => $cost,
            'buyer_product_status' => true, 'seller_product_status' => $item['available'],
            'unlimited_stock' => $stock === null, 'stock' => $stock ?? 0,
        ];
    }

    private function read(array $request): array
    {
        return self::configured() && $this->sameAccount($request)
            ? $this->call('status', ['reference' => $request['ref_id']]) : ['error' => 'invalid_response'];
    }

    /** Hanya kolom yang diperiksa di sini yang tersimpan. accounts sengaja tidak pernah disalin. */
    private function canonical(array $request, array $data): array
    {
        [$variant, $sku] = self::code($request['buyer_sku_code']);
        $cost = $data['total_cost_idr'] ?? null;
        if (($data['reference'] ?? null) !== $request['ref_id'] || ($data['variant_id'] ?? null) !== $variant
            || ($data['sku'] ?? null) !== $sku || ($data['target'] ?? null) !== $request['destination']
            || ! is_int($cost) || $cost < 1 || ! is_string($data['ref_id'] ?? null)) {
            return ['error' => 'invalid_response'];
        }
        // Pesanan nyata selalu tersimpan bersama potongan saldo, jadi gagal hanya final setelah modalnya
        // kembali penuh. Data uji tidak pernah dipotong.
        $returned = [$data['refunded'] ?? null, $data['refunded_amount_idr'] ?? null]
            === (config('partners.omnisaku.mode') === 'live' ? [true, $cost] : [false, 0]);
        [$status, $rc] = match ($data['status'] ?? null) {
            'pending', 'processing' => ['Pending', '03'],
            'success' => ['Sukses', '00'],
            'failed' => $returned ? ['Gagal', '02'] : ['Pending', '99'],
            default => ['Pending', '99'],
        };

        return [
            ...self::identity($request), 'status' => $status, 'rc' => $rc, 'price' => $cost,
            'provider_ref' => mb_substr($data['ref_id'], 0, 64), 'provider_status' => mb_substr((string) ($data['status'] ?? ''), 0, 40),
            'refunded' => ($data['refunded'] ?? null) === true,
        ];
    }

    private static function identity(array $request): array
    {
        return array_intersect_key($request, array_flip(['ref_id', 'customer_no', 'buyer_sku_code']));
    }

    /** @return array{0: int, 1: string} */
    private static function code(string $code): array
    {
        if (! preg_match('/\A([1-9][0-9]{0,17}):('.self::SKU.')\z/', $code, $parts)) {
            throw new H2hException('99', 'Kode produk digital tidak dikenal.', 503);
        }

        return [(int) $parts[1], $parts[2]];
    }

    private function sameAccount(array $request): bool
    {
        return hash_equals(SupplierRegistry::account(SupplierRegistry::OMNISAKU), (string) ($request['account'] ?? ''));
    }

    /** @return array{data?: array, meta?: array, http?: int, code?: ?string, error?: string} */
    private function call(string $endpoint, array $payload, ?Closure $configure = null): array
    {
        $secret = self::secret();
        if ($secret === null) {
            throw new H2hException('99', 'Kunci produk digital tidak tersedia.', 503);
        }
        $path = self::PATH.$endpoint;
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $time = (string) now()->getTimestamp();
        $nonce = bin2hex(random_bytes(16));
        $signature = hash_hmac('sha256', implode("\n", ['sakustok', 'POST', $path, $time, $nonce, hash('sha256', $body)]), $secret);
        try {
            $client = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(12)->withHeaders([
                'X-Partner' => 'sakustok', 'X-Timestamp' => $time, 'X-Nonce' => $nonce, 'X-Signature' => $signature,
            ])->withBody($body, 'application/json');
            if ($configure) {
                $configure($client);
            }
            $response = $client->post(self::ORIGIN.$path);
        } catch (ConnectionException) {
            return ['error' => 'network'];
        }
        $reply = $response->json();
        if (! is_array($reply)) {
            return ['error' => 'invalid_response'];
        }
        if (in_array($response->status(), [200, 201], true) && ($reply['success'] ?? null) === true
            && ($reply['environment'] ?? null) === config('partners.omnisaku.mode') && is_array($reply['data'] ?? null)) {
            return ['data' => $reply['data'], 'meta' => is_array($reply['meta'] ?? null) ? $reply['meta'] : []];
        }
        $code = $reply['code'] ?? null;

        return ['http' => ($reply['success'] ?? null) === false ? $response->status() : 0, 'code' => is_string($code) ? $code : null];
    }
}
