@props(['payment' => null, 'bill' => null])
<div class="fund-manual">
    <div class="fund-manual-due">
        <p><x-binance-symbol /> Kirim lewat Binance Pay</p>
        <div class="fund-manual-amount" x-data="paymentCode">
            <strong class="fund-figure"><span x-ref="account" @if (!$payment) x-text="bill?.binance?.usdt" @endif>{{ $payment['usdt'] ?? '' }}</span> USDT</strong>
            <button type="button" x-cloak @click="copy()" aria-label="Salin jumlah USDT" title="Salin jumlah USDT" :class="{ 'is-copied': copied }">
                <span x-show="!copied"><x-sks-icon name="copy" size="17" /></span>
                <span x-show="copied"><x-sks-icon name="check" size="18" /></span>
            </button>
            <span class="sr-only" role="status" x-text="copied ? 'Jumlah USDT disalin' : ''"></span>
            <span class="fund-caption" x-cloak x-show="failed" role="status">Jumlah dipilih. Gunakan menu salin di perangkat Anda.</span>
        </div>
        <p>Saldo masuk <b @if (!$payment) x-text="money(bill?.summary?.credit)" @endif>{{ $bill ? 'Rp'.number_format($bill->amount, 0, ',', '.') : '' }}</b></p>
        <p class="fund-caption">Kurs efektif 1 USDT ≈ <span @if (!$payment) x-text="bill?.binance?.rate" @endif>{{ $payment['rate'] ?? '' }}</span></p>
    </div>
    <div x-data="paymentCode" class="grid min-w-0 gap-1 text-left">
        <div class="fund-party">
            <label for="pay-id" class="fund-label">Pay ID</label>
            <strong @if (!$payment) x-text="bill?.binance?.account" @endif>{{ $payment['account'] ?? '' }}</strong>
        </div>
        <div class="flex min-w-0 gap-2">
            <input readonly id="pay-id" x-ref="account" @if (!$payment) :value="bill?.binance?.payId" @else value="{{ $payment['payId'] }}" @endif
                   class="min-w-0 flex-1 rounded-xl border-slate-300 font-mono text-base">
            <button type="button" class="sks-secondary" @click="copy()" aria-label="Salin Pay ID" aria-live="polite" x-cloak x-text="copied ? 'Disalin' : 'Salin'">Salin</button>
        </div>
        <span class="fund-caption" x-cloak x-show="failed" role="status">Pay ID sudah dipilih. Gunakan menu salin di perangkat Anda.</span>
    </div>
    <p class="fund-caption text-left">Cocokkan nama dan Pay ID sebelum mengirim. Gunakan Binance Pay. Jangan kirim melalui jaringan blockchain.</p>
    <form method="POST" class="grid min-w-0 gap-2 text-left"
          @if ($bill) action="{{ route('deposits.binance', $bill) }}" x-data="{ sending: false }" @submit="sending ? $event.preventDefault() : sending = true"
          @else :action="bill?.submit" @submit.prevent="sendProof($event)" @endif>
        @csrf
        <label class="fund-label" for="binance-reference">Order ID atau TxID</label>
        <input type="text" name="binance_reference" id="binance-reference" required minlength="6" maxlength="120"
               autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Tempel dari riwayat Binance Pay"
               class="w-full min-w-0 rounded-xl border-slate-300 text-base">
        @if (!$bill)
            <p x-show="proofError" x-text="proofError" role="alert" class="text-sm font-semibold text-rose-800"></p>
        @endif
        <button class="sks-primary w-full" type="submit" :disabled="sending" x-text="sending ? 'Mengirim…' : 'Kirim bukti pembayaran'">Kirim bukti pembayaran</button>
    </form>
    <p class="fund-caption">Saldo masuk setelah admin memeriksa dana yang diterima.</p>
</div>
