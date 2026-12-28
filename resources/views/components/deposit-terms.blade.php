@props(['confirm' => false, 'live' => false])
<div class="fund-terms">
    <div class="flex items-start gap-2">
        <x-sks-icon name="shield" size="18" class="mt-0.5" />
        <p><strong>Saldo deposit tidak dapat ditarik tunai</strong> atau dicairkan ke rekening. Gunakan saldo untuk membeli produk. Jika pesanan gagal, harga pesanan kembali ke saldo.</p>
    </div>
    @if ($confirm)
        <label @if ($live) x-cloak x-show="summary" @endif>
            <input type="checkbox" name="terms" value="1" @if ($live) x-model="accepted" :required="!!summary" :disabled="!summary" @else required @endif>
            <span>Saya menyetujui rincian dan <a href="{{ route('member.guide', 'ketentuan') }}#deposit" target="_blank" rel="noopener">ketentuan deposit</a>.</span>
        </label>
    @else
        <a href="{{ route('member.guide', 'ketentuan') }}#deposit">Baca ketentuan deposit</a>
    @endif
</div>
