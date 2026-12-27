@props(['logos' => []])
{{-- Alur satu transaksi H2H: request dari server reseller, status akhir, lalu callback. --}}
<div {{ $attributes->class('h2h-preview') }} aria-hidden="true">
    <div class="h2h-request">
        <p><b>POST</b> /api/v1/transactions</p>
        <pre><code>{
  <i>"ref_id"</i>: "INV-240087",
  <i>"sku"</i>: "ML86",
  <i>"destination"</i>: "123456789",
  <i>"zone"</i>: "2345"
}</code></pre>
    </div>
    <div class="h2h-result">
        <div class="h2h-item">
            <x-brand-logo brand="Mobile Legends" type="game" size="54" />
            <span><strong>86 Diamonds</strong><small>Mobile Legends · Indonesia</small></span>
            <em>Sukses</em>
        </div>
        <dl>
            <div><dt>ref_id</dt><dd>INV-240087</dd></div>
            <div><dt>SN</dt><dd>240087518834</dd></div>
        </dl>
        <p><x-sks-icon name="check" size="16" /> Callback diterima server Anda</p>
    </div>
    <div class="h2h-logos">
        @foreach ($logos as $logo)
            <span class="brand-logo" style="--logo: 48px"><img src="{{ $logo }}" alt="" width="48" height="48"></span>
        @endforeach
    </div>
</div>
