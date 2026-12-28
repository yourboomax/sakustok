@php
    $player = ['sku' => 'DEV-SUCCESS', 'destination' => '0012345'];
    $order = ['ref_id' => 'ORDER-001', ...$player];
    $pending = [
        'trx_id' => 'SKS01KCT6ZKFPE91234567890ABCD', ...$order, 'zone' => null, 'price' => 1500,
        'status' => 'pending', 'sn' => null, 'message' => 'Transaksi sedang diproses.',
        'created_at' => '2026-12-18T12:00:00+07:00',
    ];
    $final = [...$pending, 'status' => 'success', 'sn' => 'DEV-0123456789', 'message' => 'Transaksi berhasil.'];
    $product = [
        'sku' => 'DEV-SUCCESS', 'name' => 'Transaksi berhasil', 'brand' => 'Development', 'region' => null, 'nominal' => null, 'needs_zone' => false,
        'description' => null, 'notes' => null, 'process_estimate' => null,
        'category' => 'sandbox', 'price' => 1500, 'status' => 'active',
    ];
    $ok = ['success' => true, 'code' => '00'];
    $examples = [
        'GET /balance' => [null, [...$ok, 'data' => ['mode' => 'sandbox', 'balance' => 1000000]]],
        'GET /products' => [null, [...$ok, 'data' => [$product], 'meta' => ['mode' => 'sandbox', 'currency' => 'IDR', 'count' => 1, 'full' => true]]],
        'GET /services' => [null, [...$ok, 'data' => [], 'meta' => ['mode' => 'sandbox', 'currency' => 'IDR', 'count' => 0, 'full' => true, 'price_unit' => 'per_1000']]],
        'GET /products/DEV-SUCCESS' => [null, [...$ok, 'data' => [
            ...$product, 'destination' => ['format' => 'numeric', 'pattern' => '^[0-9]{3,32}$'], 'zone' => null,
        ]]],
        'GET /categories' => [null, [...$ok, 'data' => [
            ['category' => 'sandbox', 'products' => 4, 'brands' => [['brand' => 'Development', 'products' => 4]]],
        ]]],
        'POST /check-id' => [$player, [...$ok, 'data' => [...$player, 'nickname' => 'Player-2345', 'simulated' => true]]],
        'POST /transactions' => [$order, [...$ok, 'data' => $pending]],
        'GET /transactions/ORDER-001' => [null, [...$ok, 'data' => $final]],
        'POST /transactions/search' => [['status' => 'success', 'limit' => 10], [...$ok, 'data' => [$final], 'meta' => ['mode' => 'sandbox', 'count' => 1, 'next_cursor' => null]]],
        'POST /transactions/delivery' => [['ref_id' => 'ORDER-001'], [...$ok, 'data' => ['trx_id' => $final['trx_id'], 'ref_id' => 'ORDER-001', 'accounts' => \App\Services\DigitalDelivery::SAMPLE]]],
        'POST /mutations/search' => [['type' => 'purchase', 'limit' => 50], [...$ok, 'data' => [], 'meta' => ['mode' => 'sandbox', 'count' => 0, 'next_cursor' => null]]],
    ];
@endphp
<section id="contoh">
    <h2>Contoh JSON</h2>
    <p>Contoh berikut memakai kunci Development. Format yang sama berlaku di Production. Untuk GET, kirim body kosong tanpa tanda kurung kurawal.</p>
    @foreach ($examples as $endpoint => [$request, $response])
        <details>
            <summary><code>{{ $endpoint }}</code></summary>
            @if ($request)
                <p>Permintaan</p>
                <pre><code data-request="{{ $endpoint }}">{{ json_encode($request, JSON_PRETTY_PRINT) }}</code></pre>
            @else
                <p>Permintaan tanpa body.</p>
            @endif
            <p>Respons HTTP 200</p>
            <pre><code data-response="{{ $endpoint }}">{{ json_encode($response, JSON_PRETTY_PRINT) }}</code></pre>
        </details>
    @endforeach
    <details>
        <summary>Contoh tarif dan pengembalian sebagian di Production</summary>
        <p>Contoh satu baris <code>GET /services</code>. Untuk memesan, gunakan SKU aktif dari katalog akun Anda.</p>
        <pre><code>{
    "sku": "SOC-1", "name": "Video Views", "brand": "Instagram",
    "description": null, "notes": null, "process_estimate": null,
    "category": "social", "service": "views", "status": "active",
    "price": 5501, "price_unit": "per_1000",
    "min_qty": 100, "max_qty": 10000, "extra_data": null
}</code></pre>
        <p>Contoh callback lanjutan untuk <a href="{{ route('docs.topic', 'social') }}">pesanan 333 unit</a>. Setelah Rp439 kembali ke saldo, biaya bersih menjadi Rp1.393.</p>
        <pre><code>{
    "data": {
        "trx_id": "SKS01KCT6ZKFPE91234567890ABCE",
        "ref_id": "ORDER-002", "sku": "SOC-1",
        "destination": "https://example.com/video/123", "zone": null,
        "price": 1832, "quantity": 333, "delivered_quantity": 200,
        "refunded_amount": 439, "status": "success", "sn": null,
        "message": "Terkirim sebagian. Dana untuk sisanya sudah kembali ke saldo.",
        "created_at": "2026-12-18T12:00:00+07:00"
    }
}</code></pre>
    </details>
    <details>
        <summary>Isi callback <code>transaction.updated</code></summary>
        <pre><code data-webhook>{{ json_encode(['data' => $final], JSON_PRETTY_PRINT) }}</code></pre>
    </details>
</section>
