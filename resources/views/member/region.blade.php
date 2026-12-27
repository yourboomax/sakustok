<x-app-layout title="Cek Region MLBB">
    <x-member-page heading="Cek Region MLBB" description="Periksa nama pemain dan wilayah akun Mobile Legends sebelum memilih produk.">
        <div class="reseller-pair">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="globe" title="Identitas pemain" />
                @if ($available)
                    <form method="POST" action="{{ route('tools.region.check') }}" class="reseller-stack grow" x-data="submitState" @submit="begin">
                        @csrf
                        <input type="hidden" name="action" value="check">
                        <label class="reseller-field">User ID
                            <input type="text" name="player" placeholder="5 sampai 12 angka" minlength="5" maxlength="12" inputmode="numeric" pattern="[0-9]{5,12}" required autocomplete="off">
                        </label>
                        <label class="reseller-field">Server ID
                            <input type="text" name="zone" placeholder="3 sampai 5 angka" minlength="3" maxlength="5" inputmode="numeric" pattern="[0-9]{3,5}" required autocomplete="off">
                        </label>
                        <p class="reseller-note">Kedua ID dikirim ke layanan pemeriksaan akun. Gunakan ID sendiri atau ID pelanggan yang mengizinkan pengecekan.</p>
                        <button type="submit" class="sks-primary mt-auto" :disabled="submitting">Cek akun</button>
                    </form>
                @else
                    <p class="reseller-note">Pemeriksaan langsung belum aktif. Lihat contoh cara membaca ID tanpa memasukkan data pelanggan.</p>
                    <div class="reseller-pair">
                        <div class="rounded-xl bg-indigo-50 p-4"><span class="text-xs text-slate-600">User ID contoh</span><strong class="mt-1 block tabular-nums">12345678</strong></div>
                        <div class="rounded-xl bg-indigo-50 p-4"><span class="text-xs text-slate-600">Server ID contoh</span><strong class="mt-1 block tabular-nums">1001</strong></div>
                    </div>
                    <form method="POST" action="{{ route('tools.region.check') }}" class="mt-auto">
                        @csrf
                        <button name="action" value="sample" type="submit" class="sks-primary w-full">Lihat contoh hasil</button>
                    </form>
                @endif
            </section>
            <section class="member-card reseller-stack">
                @if ($result)
                    <x-tool-heading icon="check" :title="$result['simulated'] ? 'Contoh hasil' : 'Akun ditemukan'" />
                    @if ($result['simulated'])
                        <p class="reseller-note">Contoh hasil pemeriksaan. Ini bukan data akun Anda.</p>
                    @endif
                    <dl class="reseller-summary">
                        <div><dt>Nama pemain</dt><dd>{{ $result['nickname'] }}</dd></div>
                        <div><dt>User ID</dt><dd>{{ $result['player'] }}</dd></div>
                        <div><dt>Server ID</dt><dd>{{ $result['zone'] }}</dd></div>
                        <div><dt>Region</dt><dd>{{ $result['region'] }} ({{ $result['country_code'] }})</dd></div>
                    </dl>
                    <div class="reseller-choices mt-auto">
                        <form method="POST" action="{{ route('tools.region.clear') }}">
                            @csrf @method('DELETE')
                            <input type="hidden" name="selection" value="{{ $selection }}">
                            <button class="sks-secondary w-full">Bersihkan</button>
                        </form>
                        @if ($brand && ! $result['simulated'])
                            <form method="POST" action="{{ route('tools.region.select') }}">
                                @csrf
                                <input type="hidden" name="selection" value="{{ $selection }}">
                                <button class="sks-primary w-full">Pilih produk</button>
                            </form>
                        @endif
                    </div>
                @else
                    <x-tool-heading icon="user" title="Letak ID pemain" />
                    <p class="reseller-note">Buka profil di dalam game. Di bawah nama pemain, angka di dalam tanda kurung adalah Server ID.</p>
                    <div class="rounded-xl border border-slate-200 px-4 py-5">
                        <p class="text-sm text-slate-600">Contoh ID di profil</p>
                        <p class="my-3 text-xl font-bold tabular-nums"><span class="text-indigo-800">12345678</span> <span class="text-teal-800">(1001)</span></p>
                        <p class="text-sm font-semibold"><span class="text-indigo-800">User ID</span> · <span class="text-teal-800">Server ID</span></p>
                    </div>
                    <p class="reseller-note">Wilayah akun perlu diperiksa melalui layanan resmi. Angka Server ID saja tidak memastikan wilayahnya.</p>
                @endif
            </section>
        </div>
    </x-member-page>
</x-app-layout>
