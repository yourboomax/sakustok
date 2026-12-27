@props(['history', 'title', 'incoming' => false])
<section class="member-card reseller-stack">
    <div class="reseller-bar">
        <x-tool-heading icon="history" :title="$title" />
        <a class="reseller-link" href="{{ route('mutations.index') }}">Lihat mutasi saldo</a>
    </div>
    <ul class="reseller-list">
        @forelse ($history as $row)
            @php($held = $row->status === 'held' && $row->expires_at?->gt(now()))
            <li>
                <div class="reseller-identity">
                    <span class="reseller-symbol"><x-sks-icon :name="$row->kind === 'voucher' ? 'ticket' : 'transfer'" /></span>
                    <div>
                        <strong>{{ $row->reference() }}</strong>
                        <small>{{ $incoming ? 'Dari #'.$row->sender_id : 'Ke #'.$row->recipient_id }} · {{ $row->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</small>
                        @if ($held)<small>Berlaku hingga {{ $row->expires_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</small>@endif
                    </div>
                </div>
                <div class="reseller-receipt">
                    <strong class="tabular-nums">Rp{{ number_format($row->amount, 0, ',', '.') }}</strong>
                    <span class="reseller-pill {{ $row->status === 'paid' ? 'is-good' : '' }}">{{ ! $held && $row->status === 'held' ? 'Menunggu pengembalian' : \App\Models\MemberTransfer::STATUSES[$row->status] }}</span>
                </div>
                @if ($held && ! $incoming)
                    <details class="reseller-cancel">
                        <summary class="reseller-link">Batalkan</summary>
                        <form class="reseller-stack" method="POST" action="{{ route('vouchers.cancel', $row) }}">
                            @csrf @method('DELETE')
                            <label class="reseller-check">
                                <input type="checkbox" name="confirm" value="1" required>
                                Tarik kembali saldo voucher ini.
                            </label>
                            <button type="submit" class="sks-secondary">Ya, batalkan voucher</button>
                        </form>
                    </details>
                @endif
            </li>
        @empty
            <li class="reseller-note">Belum ada aktivitas.</li>
        @endforelse
    </ul>
    @if ($history->hasPages()){{ $history->links() }}@endif
</section>
