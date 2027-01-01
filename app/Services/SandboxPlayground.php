<?php

namespace App\Services;

use App\Services\Suppliers\MockDriver;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

class SandboxPlayground
{
    public const REFERENCE = '/^DEV-[A-Z0-9]{10}$/D';

    public const ACTIONS = [
        'balance' => 'Cek saldo', 'products' => 'Daftar produk',
        'success' => 'Transaksi sukses', 'failed' => 'Transaksi gagal',
        'pending' => 'Transaksi pending', 'status' => 'Cek status',
    ];

    public function run(Session $session, int $userId, string $action, ?string $ref): array
    {
        $key = "playground.$userId";
        $orders = $session->get($key, []);
        $path = 'GET /api/v1/'.$action;
        $body = '';
        $webhook = null;
        $failed = false;

        if ($action === 'balance') {
            $data = ['mode' => 'sandbox', 'balance' => 1000000];
            $hint = 'Saldo Development selalu Rp1.000.000. Lanjutkan ke daftar produk.';
        } elseif ($action === 'products') {
            $data = [];
            foreach (MockDriver::PRODUCTS as $sku => [$name, $cost]) {
                $data[] = compact('sku', 'name') + ['brand' => 'Development', 'region' => null, 'nominal' => null, 'needs_zone' => false,
                    'category' => 'sandbox', 'price' => $cost + 500, 'status' => 'active'];
            }
            $hint = 'SKU Development menentukan hasil transaksi. Pilih transaksi untuk melihat alurnya.';
        } else {
            if ($action === 'status') {
                if (! isset($orders[$ref])) {
                    return ['error' => 'Referensi tidak ditemukan. Buat transaksi di sesi ini lebih dahulu.'];
                }
                $data = $orders[$ref];
                $path = 'GET /api/v1/transactions/'.$ref;
            } else {
                $ref = 'DEV-'.Str::upper(Str::random(10));
                $sku = 'DEV-'.strtoupper($action);
                $input = ['ref_id' => $ref, 'sku' => $sku, 'destination' => '081234567890'];
                $path = 'POST /api/v1/transactions';
                $body = json_encode($input, JSON_THROW_ON_ERROR);
                $data = $input + [
                    'trx_id' => 'SKS'.Str::ulid(), 'zone' => null, 'price' => MockDriver::PRODUCTS[$sku][1] + 500,
                    'status' => $action, 'sn' => $action === 'success' ? 'DEV-'.substr($ref, -10) : null,
                    'message' => match ($action) {
                        'success' => 'Transaksi berhasil.', 'failed' => 'Transaksi gagal.',
                        'pending' => 'Transaksi sedang diproses.',
                    },
                    'created_at' => now()->toIso8601String(),
                ];
                $session->put($key, array_slice([$ref => $data] + $orders, 0, 5, true));
            }
            $failed = $data['status'] === 'failed';
            $hint = match ($data['status']) {
                'pending' => 'Masih diproses. Cek status dengan referensi yang sama dan jangan membuat pesanan baru. SKU ini selalu pending.',
                'failed' => 'Gagal final (30). Periksa tujuan sebelum membuat pesanan baru dengan referensi baru.',
                'success' => 'Berhasil final. Simpan SN dan gunakan referensi yang sama untuk mencocokkan status.',
            };
            if ($data['status'] !== 'pending') {
                $webhook = "POST <CALLBACK_URL>\nX-SakuStok-Event: transaction.updated\nX-SakuStok-Event-Id: <UUID>\nX-SakuStok-Signature: <HMAC_SHA256>\nContent-Type: application/json\n\n".json_encode(['data' => $data], JSON_THROW_ON_ERROR);
            }
        }

        $response = ['success' => ! $failed, 'code' => $failed ? '30' : '00', 'data' => $data];
        if ($action === 'products') {
            $response['meta'] = ['mode' => 'sandbox', 'currency' => 'IDR', 'count' => count($data), 'full' => true];
        }
        $request = "$path\nX-API-Key: <API_KEY_DEVELOPMENT>\nX-Timestamp: <UNIX_SECONDS>\nX-Signature: <HMAC_SHA256>\nContent-Type: application/json\n\n$body";
        $response = json_encode($response, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        return compact('request', 'response', 'hint', 'ref', 'webhook');
    }
}
