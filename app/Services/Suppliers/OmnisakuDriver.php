<?php

namespace App\Services\Suppliers;

use App\Services\CatalogSnapshot;
use App\Services\H2hException;
use App\Services\TradingMode;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Semua produk Omnisaku pada harga modal, lewat kontrak privat H2H v1.
 *
 * Kuncinya khusus untuk jalur ini, bukan kunci Digiflazz atau VIP. Berkasnya ditulis panel owner
 * Omnisaku dan dapat diganti kapan saja, jadi dibaca ulang pada setiap permintaan.
 *
 * Omnisaku mengenali referensi SakuStok, jadi pesanan yang responsnya hilang dicari lewat status.
 *
 * Data akun pelanggan hanya dibaca oleh accounts(). Data itu tidak pernah masuk respons yang
 * disimpan sebagai bukti, log, webhook, SN atau CSV.
 *
 * Kode disimpan sebagai "ID_VARIAN:SKU" karena kontrak meminta keduanya. Jenis, wilayah dan versi isian paket
 * disimpan bersama upaya, supaya kiriman ulang selalu sama dengan kiriman pertama.
 */
final class OmnisakuDriver implements GuardedDriver, TracksOrders
{
    use GuardsSend;

    // Tetap di kode, supaya salah konfigurasi tidak mengirim tanda tangan atau tujuan ke alamat lain.
    private const ORIGIN = 'https://omnisaku.com';

    private const PATH = '/api/partner/v1/h2h/';

    private const TYPES = ['game', 'ppob', 'digital', 'sosmed'];

    private const PER_PAGE = 500;

    private const CATALOG_RETRY_SECONDS = [1, 2];

    /**
     * Kiriman ini pasti tidak membuat pesanan. Hanya bukti gagal pada kiriman pertama: sesudah kiriman
     * ulang, kiriman sebelumnya mungkin masih diproses. nonce_used sengaja tidak termasuk.
     */
    private const REJECTED = [
        400 => ['invalid_request', 'https_required'], 401 => ['invalid_signature'], 403 => ['ip_not_allowed', 'https_required'],
        422 => ['out_of_stock', 'price_changed', 'invalid_request', 'sku_mismatch', 'not_available', 'region_mismatch', 'input_changed',
            'invalid_target', 'invalid_quantity'],
        503 => ['h2h_disabled', 'disabled', 'unavailable'],
    ];

    /** Penyebab yang dapat diperbaiki operator, ditampilkan di riwayat sinkronisasi admin. */
    private const CLOSED = [
        'disabled' => 'Omnisaku belum mengaktifkan API Privat SakuStok. Owner mengaturnya di panel Omnisaku.',
        'h2h_disabled' => 'Omnisaku belum membuka pesanan semua produk. Owner menekan Aktifkan semua produk di menu API Privat SakuStok.',
        'ip_not_allowed' => 'IP server SakuStok belum tercatat di Omnisaku. Owner mengisinya di menu API Reseller, lalu mengaktifkan ulang API Privat SakuStok.',
        'invalid_signature' => 'Omnisaku menolak kunci atau jam server. Periksa berkas kunci dan sinkronisasi waktu.',
    ];

    private const ACCOUNT_FIELDS = ['username', 'password', 'code', 'notes'];

    public static function configured(): bool
    {
        return self::secret() !== null;
    }

    /** Terpisah dari izin membuat pesanan: notifikasi tetap diterima saat penjualan dihentikan. */
    public static function verifyNotification(string $body, string $signature): bool
    {
        if (config('partners.omnisaku.mode') !== 'live' || TradingMode::current() !== 'live' || ($secret = self::secret()) === null) {
            throw new H2hException('99', 'Penerima belum tersedia.', 503);
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $signature);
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

    /** Penyebab pesanan nyata belum dapat dikirim, untuk panel admin. Null berarti jalurnya terbuka. */
    public static function issue(): ?string
    {
        return match (true) {
            ! self::enabled() => 'Kunci API Omnisaku belum siap di server.',
            config('partners.omnisaku.orders') !== true => 'Pesanan baru masih ditutup di server SakuStok.',
            ! SupplierRegistry::fresh(SupplierRegistry::OMNISAKU) => 'Omnisaku belum membuka pesanan atau katalognya belum diperbarui.',
            default => null,
        };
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
            throw new H2hException('99', 'Jalur Omnisaku belum siap.', 503);
        }
    }

    private function order(array $request, ?Closure $configure = null): array
    {
        $reply = $this->purchase($request, $configure);
        if (isset(self::CLOSED[$reply['code'] ?? ''])) {
            SupplierRegistry::refuse(SupplierRegistry::OMNISAKU);
        }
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
            throw new H2hException('99', 'Jalur Omnisaku belum siap.', 503);
        }

        return $this->call('orders', ['reference' => $request['ref_id'], 'max_price' => $request['max_price'],
            ...self::package($request['buyer_sku_code'], $request['terms'] ?? [], $request['destination'], $request['zone'] ?? null),
            ...array_filter(array_intersect_key($request, ['quantity' => true, 'extra_data' => true]), fn ($value) => $value !== null)], $configure);
    }

    public function status(array $request, array $accepted): array
    {
        $reply = $this->read($request);
        if (($reply['http'] ?? null) === 404 && $reply['code'] === 'not_found') {
            return ['error' => 'not_found'];
        }

        $raw = $this->answer($request, $reply);
        if (isset($accepted['provider_ref'], $raw['provider_ref']) && $accepted['provider_ref'] !== $raw['provider_ref']) {
            return ['error' => 'invalid_response'];
        }

        return $raw;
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

    /** Selama Digiflazz masih sumber utama, Omnisaku hanya melengkapi produk digital. Paket Development selalu dibaca lengkap. */
    private static function types(): array
    {
        return SupplierRegistry::primary() === SupplierRegistry::OMNISAKU || config('partners.omnisaku.mode') === 'sandbox' ? self::TYPES : ['digital'];
    }

    /** Null bila sidik katalog tidak dapat dibaca. Nilainya hanya berubah bila isi katalog berubah. */
    public function version(): ?string
    {
        $versions = [];
        foreach (self::types() as $type) {
            $version = $this->page($type, 1, 1)['meta']['version'] ?? null;
            if (! is_string($version) || $version === '') {
                return null;
            }
            $versions[] = $version;
        }

        return hash('sha256', implode('|', $versions));
    }

    /** Validasi versi per jenis sebelum melepas halaman pertama ke pemanggil. */
    public function pricelist(): \Generator
    {
        $versions = [];
        foreach (self::types() as $type) {
            for ($try = 1; ($found = $this->listing($type)) === null; $try++) {
                if ($try === 3) {
                    throw new H2hException('99', 'Versi atau jumlah katalog berubah. Harga terakhir dipertahankan.');
                }
            }
            [$rows, $version] = $found;
            $versions[] = $version;
            foreach ($rows->batches(self::PER_PAGE) as $batch) {
                foreach ($batch as $row) {
                    yield $row;
                }
            }
            unset($found, $rows);
        }

        // Versi saat pemeriksaan awal bisa sudah berubah sewaktu unduhan dimulai.
        return hash('sha256', implode('|', $versions));
    }

    /** @return array{CatalogSnapshot, string}|null */
    private function listing(string $type): ?array
    {
        $rows = new CatalogSnapshot;
        $first = null;
        for ($page = 1; $page <= 200; $page++) {
            $reply = $this->page($type, $page, self::PER_PAGE);
            $meta = $reply['meta'] ?? [];
            if (! isset($reply['data']) || ! array_is_list($reply['data']) || count($reply['data']) > self::PER_PAGE
                || ($meta['page'] ?? null) !== $page || ! is_int($meta['last_page'] ?? null) || $meta['last_page'] < $page
                || ! is_int($meta['total'] ?? null) || $meta['total'] < 0) {
                throw new H2hException('99', "Katalog {$type} halaman {$page} tidak valid. Harga terakhir dipertahankan.");
            }
            $identity = [$meta['version'] ?? null, $meta['total'], $meta['last_page']];
            $first ??= $identity;
            if ($identity !== $first) {
                return null;
            }
            foreach ($reply['data'] as $item) {
                $row = is_array($item) && ($item['type'] ?? null) === $type ? OmnisakuOffer::from($item) : null;
                if ($row === null || ! $rows->append($row)) {
                    throw new H2hException('99', 'Paket katalog tidak valid atau ganda. Harga terakhir dipertahankan.');
                }
            }
            if ($page === $meta['last_page']) {
                return is_string($first[0]) && $first[0] !== '' && count($rows) === $meta['total'] ? [$rows, $first[0]] : null;
            }
        }

        throw new H2hException('99', 'Katalog belum lengkap. Harga terakhir dipertahankan.');
    }

    private function page(string $type, int $page, int $size): array
    {
        // Hanya pembacaan katalog yang boleh diulang di sini. Setiap panggilan membuat nonce dan tanda tangan baru.
        $payload = ['type' => $type, 'page' => $page, 'per_page' => $size];
        for ($attempt = 0; ; $attempt++) {
            $reply = $this->call('catalog', $payload);
            if (isset(self::CLOSED[$reply['code'] ?? ''])) {
                throw new SupplierClosed('99', self::CLOSED[$reply['code']]);
            }
            if (isset($reply['data'])) {
                return $reply;
            }
            $http = $reply['http'] ?? 0;
            $network = ($reply['error'] ?? null) === 'network';
            $delay = self::CATALOG_RETRY_SECONDS[$attempt] ?? null;
            if ($delay === null || (! $network && ! in_array($http, [408, 500, 502, 503, 504], true))) {
                $reason = $network ? 'koneksi terputus' : ($http ? "HTTP {$http}" : 'jawaban tidak valid');
                throw new H2hException('99', "Katalog {$type} halaman {$page} gagal dibaca ({$reason}). Harga terakhir dipertahankan.");
            }
            Sleep::for($delay)->seconds();
        }
    }

    /**
     * Katalog tetap terbaca saat pesanan ditutup, jadi saklar Omnisaku diperiksa lewat cek nama untuk paket yang
     * tidak ada. Tidak ada pesanan yang dibuat. Null berarti jawabannya tidak pasti.
     */
    public function accepting(): ?bool
    {
        $reply = $this->call('nickname', ['variant_id' => 999999999999, 'sku' => 'PERIKSA-999999999999', 'region' => null, 'input_version' => null, 'target' => '1']);

        return match ($reply['code'] ?? null) {
            'not_available' => true,
            'h2h_disabled', 'disabled' => false,
            default => null,
        };
    }

    /** Null berarti akun tidak ditemukan. */
    public function nickname(string $code, array $terms, string $destination, ?string $zone): ?string
    {
        $reply = $this->call('nickname', self::package($code, $terms, $destination, $zone));
        $name = $reply['data']['nickname'] ?? null;
        if (is_string($name) && trim($name) !== '') {
            return mb_substr(trim($name), 0, 100);
        }
        if (in_array($reply['code'] ?? null, ['account_not_found', 'invalid_target'], true)) {
            return null;
        }
        throw new H2hException('22', 'Cek nama sedang tidak tersedia. Coba lagi nanti.', 503);
    }

    public function balance(): ?int
    {
        return null;
    }

    /** Paket dan tujuannya. Wilayah dan versi isian wajib dikirim persis seperti katalog, termasuk null. */
    private static function package(string $code, array $terms, string $destination, ?string $zone): array
    {
        [$variant, $sku] = self::code($code);
        if (! array_key_exists('region', $terms) || ! array_key_exists('input_version', $terms)) {
            throw new H2hException('99', 'Paket ini belum memiliki data katalog lengkap.', 503);
        }

        return ['variant_id' => $variant, 'sku' => $sku, 'region' => $terms['region'], 'input_version' => $terms['input_version'],
            'target' => $destination, ...($zone === null ? [] : ['target_zone' => $zone])];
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
        $sn = $data['sn'] ?? null;
        $expected = ['reference' => $request['ref_id'], 'variant_id' => $variant, 'sku' => $sku, 'type' => $request['terms']['type'] ?? null,
            'region' => $request['terms']['region'] ?? null, 'target' => $request['destination'], 'target_zone' => $request['zone'] ?? null, 'quantity' => $request['quantity'] ?? 1];
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $data) || $data[$key] !== $value) {
                return ['error' => 'invalid_response'];
            }
        }
        if (($sn !== null && ! is_string($sn)) || ! is_int($cost) || $cost < 1 || ! is_string($data['ref_id'] ?? null)) {
            return ['error' => 'invalid_response'];
        }
        $back = $data['refunded_amount_idr'] ?? null;
        $delivered = $data['delivered_quantity'] ?? null;
        $gradual = $expected['type'] === 'sosmed';
        if ($gradual && (! is_int($back) || $back < 0 || $back > $cost || ! is_bool($data['refunded'] ?? null)
            || $cost > $request['max_price'] || ! isset($request['quantity']) || trim($data['ref_id']) === '' || strlen($data['ref_id']) > 64
            || ! in_array($data['status'] ?? null, ['pending', 'processing', 'failed', 'partial', 'success'], true)
            || ($data['status'] === 'partial' && ($data['refunded'] || $back >= $cost))
            || ($data['status'] === 'success' && ($back !== 0 || $data['refunded'] || ($delivered !== null && $delivered !== $expected['quantity'])))
            || ($delivered !== null && (! is_int($delivered) || $delivered < 0 || $delivered > $expected['quantity'])))) {
            return ['error' => 'invalid_response'];
        }
        // Gagal hanya final setelah modalnya kembali penuh. Sebelum itu pesanan masih dapat berhasil.
        $returned = [$data['refunded'] ?? null, $back] === [true, $cost];
        [$status, $rc] = match ($data['status'] ?? null) {
            'pending', 'processing' => ['Pending', '03'],
            'success' => ['Sukses', '00'],
            'failed' => $returned ? ['Gagal', '02'] : ['Pending', '99'],
            // Terkirim sebagian baru final setelah Omnisaku menetapkan modal yang kembali. Nominalnya tidak pernah ditebak dari jumlah.
            'partial' => match (true) {
                ! $gradual => ['Pending', '99'],
                $back > 0 && $back < $cost => ['Sukses', '00'],
                default => ['Pending', '03'],
            },
            default => ['Pending', '99'],
        };

        return [
            ...self::identity($request), 'status' => $status, 'rc' => $rc, 'price' => $cost,
            'provider_ref' => mb_substr($data['ref_id'], 0, 64), 'provider_status' => mb_substr((string) ($data['status'] ?? ''), 0, 40),
            'refunded' => ($data['refunded'] ?? null) === true,
            ...($gradual ? ['quantity' => $expected['quantity'], 'refunded_amount' => $back, 'delivered_quantity' => $delivered] : []),
            // Nomor seri dapat menyusul sesudah sukses. Kolomnya hanya ada bila nilainya ada.
            ...(! $gradual && filled($sn) ? ['sn' => $sn] : []),
        ];
    }

    private static function identity(array $request): array
    {
        return array_intersect_key($request, array_flip(['ref_id', 'customer_no', 'buyer_sku_code', 'quantity', 'extra_hash']));
    }

    /** @return array{0: int, 1: string} */
    private static function code(string $code): array
    {
        if (! preg_match('/\A([1-9][0-9]{0,17}):('.OmnisakuOffer::SKU.')\z/', $code, $parts)) {
            throw new H2hException('99', 'Kode produk Omnisaku tidak dikenal.', 503);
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
            throw new H2hException('99', 'Kunci Omnisaku tidak tersedia.', 503);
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
        // Gateway dapat mengembalikan HTML. Gunakan status HTTP hanya untuk klasifikasi gangguan katalog.
        if ($endpoint === 'catalog' && $response->failed()) {
            return ['http' => $response->status(), 'code' => is_string($reply['code'] ?? null) ? $reply['code'] : null];
        }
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
