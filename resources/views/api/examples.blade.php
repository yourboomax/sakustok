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
        <summary>Isi callback <code>transaction.updated</code></summary>
        <pre><code data-webhook>{{ json_encode(['data' => $final], JSON_PRETTY_PRINT) }}</code></pre>
    </details>
</section>
