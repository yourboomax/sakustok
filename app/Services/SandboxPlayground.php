<?php

namespace App\Services;

use App\Services\Suppliers\MockDriver;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

class SandboxPlayground
{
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
            $hint = 'Saldo uji selalu tetap. Lanjutkan dengan melihat SKU sandbox.';
        } elseif ($action === 'products') {
            $data = [];
            foreach (MockDriver::PRODUCTS as $sku => [$name, $cost]) {
                $data[] = compact('sku', 'name') + ['brand' => 'Sandbox', 'region' => null, 'needs_zone' => false,
                    'category' => 'sandbox', 'price' => $cost + 500, 'status' => 'active'];
            }
            $hint = 'Pilih salah satu simulasi transaksi. Harga contoh mengikuti katalog uji bawaan.';
        } else {
            if ($action === 'status') {
                if (! isset($orders[$ref])) {
                    return ['error' => 'Referensi tidak ditemukan. Jalankan transaksi uji dalam sesi ini dahulu.'];
                }
                $data = $orders[$ref];
                $path = 'GET /api/v1/transactions/'.$ref;
            } else {
                $ref = 'UJI-'.Str::upper(Str::random(10));
                $sku = 'TEST-'.strtoupper($action);
                $input = ['ref_id' => $ref, 'sku' => $sku, 'destination' => '081234567890'];
                $path = 'POST /api/v1/transactions';
                $body = json_encode($input, JSON_THROW_ON_ERROR);
                $data = $input + [
                    'trx_id' => 'SKS'.Str::ulid(), 'zone' => null, 'price' => MockDriver::PRODUCTS[$sku][1] + 500,
                    'status' => $action, 'sn' => $action === 'success' ? 'SBX-'.substr($ref, -10) : null,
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
                'pending' => 'Masih diproses. Cek status dengan referensi yang sama. Jangan pesan ulang. Simulasi ini tetap pending.',
                'failed' => 'Gagal final (30). Periksa tujuan sebelum membuat pesanan baru dengan referensi baru.',
                'success' => 'Berhasil final. Simpan SN dan gunakan referensi yang sama untuk mencocokkan status.',
            };
            if ($data['status'] !== 'pending') {
                $webhook = "POST <URL_WEBHOOK_SANDBOX>\nX-SakuStok-Event: transaction.updated\nX-SakuStok-Event-Id: <UUID>\nX-SakuStok-Signature: <HMAC_SHA256>\nContent-Type: application/json\n\n".json_encode(['data' => $data], JSON_THROW_ON_ERROR);
            }
        }

        $response = ['success' => ! $failed, 'code' => $failed ? '30' : '00', 'data' => $data];
        if ($action === 'products') {
            $response['meta'] = ['mode' => 'sandbox', 'currency' => 'IDR', 'count' => count($data), 'full' => true];
        }
        $request = "$path\nX-API-Key: <API_KEY_SANDBOX>\nX-Timestamp: <UNIX_SECONDS>\nX-Signature: <HMAC_SHA256>\nContent-Type: application/json\n\n$body";
        $response = json_encode($response, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        return compact('request', 'response', 'hint', 'ref', 'webhook');
    }
}
