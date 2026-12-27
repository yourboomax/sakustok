@php
    $player = ['sku' => 'TEST-SUCCESS', 'destination' => '0012345'];
    $order = ['ref_id' => 'ORDER-001', ...$player];
    $pending = [
        'trx_id' => 'SKS01KCT6ZKFPE91234567890ABCD', ...$order, 'zone' => null, 'price' => 1500,
        'status' => 'pending', 'sn' => null, 'message' => 'Transaksi sedang diproses.',
        'created_at' => '2026-12-18T12:00:00+07:00',
    ];
    $final = [...$pending, 'status' => 'success', 'sn' => 'SBX-0123456789', 'message' => 'Transaksi berhasil.'];
    $ok = ['success' => true, 'code' => '00'];
    $examples = [
        'GET /balance' => [null, [...$ok, 'data' => ['mode' => 'sandbox', 'balance' => 1000000]]],
        'GET /products' => [null, [...$ok, 'data' => [[
            'sku' => 'TEST-SUCCESS', 'name' => 'Uji berhasil', 'brand' => 'Sandbox', 'region' => null, 'needs_zone' => false,
            'description' => null, 'notes' => null, 'process_estimate' => null,
            'category' => 'sandbox', 'price' => 1500, 'status' => 'active',
        ]], 'meta' => ['mode' => 'sandbox', 'currency' => 'IDR', 'count' => 1, 'full' => true]]],
        'GET /products/TEST-SUCCESS' => [null, [...$ok, 'data' => [
            'sku' => 'TEST-SUCCESS', 'name' => 'Uji berhasil', 'brand' => 'Sandbox', 'region' => null, 'needs_zone' => false,
            'description' => null, 'notes' => null, 'process_estimate' => null,
            'category' => 'sandbox', 'price' => 1500, 'status' => 'active',
            'destination' => ['format' => 'numeric', 'pattern' => '^[0-9]{3,32}$'], 'zone' => null,
        ]]],
        'GET /categories' => [null, [...$ok, 'data' => [
            ['category' => 'sandbox', 'products' => 4, 'brands' => [['brand' => 'Sandbox', 'products' => 4]]],
        ]]],
        'POST /check-id' => [$player, [...$ok, 'data' => [...$player, 'nickname' => 'Sandbox-2345', 'simulated' => true]]],
        'POST /transactions' => [$order, [...$ok, 'data' => $pending]],
        'GET /transactions/ORDER-001' => [null, [...$ok, 'data' => $final]],
        'POST /transactions/search' => [['status' => 'success', 'limit' => 10], [...$ok, 'data' => [$final], 'meta' => ['mode' => 'sandbox', 'count' => 1, 'next_cursor' => null]]],
        'POST /transactions/delivery' => [['ref_id' => 'ORDER-001'], [...$ok, 'data' => ['trx_id' => $final['trx_id'], 'ref_id' => 'ORDER-001', 'accounts' => [
            ['username' => 'uji@example.test', 'password' => 'dummy-only', 'code' => null, 'notes' => null],
        ]]]],
        'POST /mutations/search' => [['type' => 'purchase', 'limit' => 50], [...$ok, 'data' => [], 'meta' => ['mode' => 'sandbox', 'count' => 0, 'next_cursor' => null]]],
    ];
@endphp
<h3 class="font-bold">Contoh JSON</h3>
<p>Contoh ini memakai katalog uji berisi satu SKU. Untuk GET, kirim body kosong tanpa tanda kurung kurawal.</p>
@foreach ($examples as $endpoint => [$request, $response])
    <details class="rounded-xl border bg-white p-4">
        <summary class="cursor-pointer break-all font-mono font-bold text-indigo-800">{{ $endpoint }}</summary>
        @if ($request)
            <p>Permintaan</p>
            <pre class="overflow-auto text-sm"><code data-request="{{ $endpoint }}">{{ json_encode($request, JSON_PRETTY_PRINT) }}</code></pre>
        @else
            <p>Permintaan tanpa body.</p>
        @endif
        <p>Respons HTTP 200</p>
        <pre class="overflow-auto text-sm"><code data-response="{{ $endpoint }}">{{ json_encode($response, JSON_PRETTY_PRINT) }}</code></pre>
    </details>
@endforeach
<details class="rounded-xl border bg-white p-4">
    <summary class="cursor-pointer font-bold">Contoh payload webhook (data simulasi)</summary>
    <pre class="overflow-auto text-sm"><code data-webhook>{{ json_encode(['data' => $final], JSON_PRETTY_PRINT) }}</code></pre>
</details>
