{{-- Satu transaksi dari request sampai callback. Nama kolomnya mengikuti dokumentasi API. --}}
@php
    $trx = 'SKS01KDHM7Q9XV3T8Z2RB5NWA6E4J';
    $json = fn (array $data) => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $samples = [
        'request' => ['Request', "POST /api/v1/transactions\nX-API-Key: sks_prod_••••••••\nX-Timestamp: 1798390800\nX-Signature: 7c1f0e…\n\n"
            .$json(['ref_id' => 'INV-240087', 'sku' => 'ML86', 'destination' => '123456789', 'zone' => '2345'])],
        'response' => ['Response', "HTTP/1.1 200 OK\n\n".$json(['success' => true, 'code' => '00', 'data' => [
            'trx_id' => $trx, 'ref_id' => 'INV-240087', 'sku' => 'ML86', 'destination' => '123456789', 'zone' => '2345',
            'status' => 'pending', 'sn' => null, 'message' => 'Transaksi sedang diproses.',
        ]])],
        'callback' => ['Callback', "POST https://server-anda.id/callback\nX-SakuStok-Event: transaction.updated\nX-SakuStok-Signature: 91ab3d…\n\n"
            .$json(['data' => ['trx_id' => $trx, 'ref_id' => 'INV-240087', 'status' => 'success', 'sn' => '240087518834', 'message' => 'Transaksi berhasil.']])],
    ];
@endphp
<div class="api-sample" x-data="{ shown: 'request' }">
    <div role="group" aria-label="Alur transaksi API">
        @foreach ($samples as $key => [$label])
            <button type="button" aria-controls="sample-{{ $key }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}"
                    :aria-pressed="shown === '{{ $key }}'" @click="shown = '{{ $key }}'">{{ $label }}</button>
        @endforeach
    </div>
    @foreach ($samples as $key => [$label, $code])
        <pre id="sample-{{ $key }}" aria-label="{{ $label }}" tabindex="0" x-show="shown === '{{ $key }}'" @unless ($loop->first) x-cloak @endunless><code>{{ $code }}</code></pre>
    @endforeach
</div>
