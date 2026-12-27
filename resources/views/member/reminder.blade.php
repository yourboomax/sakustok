<x-app-layout title="Pengingat saldo">
    <x-member-page heading="Pengingat saldo" description="Tampilkan peringatan di beranda saat saldo sama dengan atau kurang dari batas yang Anda pilih.">
        <div class="reseller-split">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="bell" title="Batas saldo">
                    <span class="reseller-pill {{ $threshold && ! $low ? 'is-good' : '' }}">{{ $low ? 'Saldo rendah' : ($threshold ? 'Aktif' : 'Nonaktif') }}</span>
                </x-tool-heading>
                <form method="POST" action="{{ route('tools.balance.save') }}" class="reseller-stack grow" x-data="{ limit: @js($threshold ?? '') }">
                    @csrf @method('PUT')
                    <label class="reseller-field">Ingatkan saya saat saldo mencapai
                        <span class="reseller-money"><span>Rp</span>
                            <input type="text" name="threshold" inputmode="numeric" x-model="limit" value="{{ $threshold }}" maxlength="12" pattern="[1-9][0-9]{0,11}" placeholder="100000" required>
                        </span>
                    </label>
                    <div class="reseller-nominals">
                        @foreach ([50000,100000,250000,500000] as $amount)
                            <button type="button" @click="limit = '{{ $amount }}'" :aria-pressed="String(limit) === '{{ $amount }}'">{{ number_format($amount, 0, ',', '.') }}</button>
                        @endforeach
                    </div>
                    <p class="reseller-note">Peringatan akan hilang saat saldo kembali di atas batas. Pengingat ini tidak melakukan deposit otomatis atau menghentikan pesanan.</p>
                    <button class="sks-primary mt-auto" type="submit">Simpan batas saldo</button>
                </form>
                @if ($threshold)
                    <form action="{{ route('tools.balance.clear') }}" method="POST">
                        @csrf @method('DELETE')
                        <button type="submit" class="sks-secondary w-full">Nonaktifkan pengingat</button>
                    </form>
                @endif
            </section>
            <aside class="member-card reseller-stack">
                <x-reseller-balance :balance="$balance" />
                <div>
                    <h2 class="text-base">Belanja 7 hari terakhir</h2>
                    <dl class="reseller-summary">
                        <div><dt>Total pesanan berhasil</dt><dd>Rp{{ number_format($spent, 0, ',', '.') }}</dd></div>
                        <div><dt>Rata-rata per hari</dt><dd>Rp{{ number_format($daily, 0, ',', '.') }}</dd></div>
                    </dl>
                </div>
                <a href="{{ route('reports.index', ['periode' => '7d']) }}" class="reseller-link mt-auto">Buka laporan transaksi</a>
            </aside>
        </div>
    </x-member-page>
</x-app-layout>
