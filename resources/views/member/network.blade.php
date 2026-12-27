@php($member = auth()->user())
<x-app-layout title="Downline">
    <x-member-page heading="Downline" description="Undang toko lain atau hubungkan akun Anda dengan toko pengundang.">
        <x-premium-tabs />
        <div class="reseller-pair">
            <section class="member-card reseller-stack">
                <x-tool-heading icon="people" title="Undang downline" />
                @if ($member->hasPremium())
                    <p class="reseller-note">Bagikan kode berikut ke toko yang Anda kenal. Mereka bisa memasukkannya di menu Premium, lalu pilih Downline.</p>
                    <x-share-code :code="$member->partner_code" />
                @else
                    <x-premium-access />
                @endif
            </section>
            <section class="member-card reseller-stack">
                <x-tool-heading icon="layers" title="Toko pengundang" />
                @if ($parent)
                    <div>
                        <p class="font-bold">{{ \App\Services\MemberNetwork::label($parent) }}</p>
                        <p class="reseller-note">Terhubung sejak {{ \Illuminate\Support\Carbon::parse($parent->joined_at)->timezone('Asia/Jakarta')->format('d/m/Y') }}</p>
                    </div>
                    <details class="mt-auto">
                        <summary class="reseller-link">Lepas hubungan</summary>
                        <form action="{{ route('network.leave') }}" method="POST" class="reseller-stack mt-3">
                            @csrf @method('DELETE')
                            <input type="hidden" name="sponsor_id" value="{{ $parent->id }}">
                            <label class="reseller-field">Kata sandi akun<input type="password" name="password" autocomplete="current-password" required></label>
                            <button type="submit" class="sks-secondary">Konfirmasi pelepasan</button>
                        </form>
                    </details>
                @else
                    <p class="reseller-note">Punya kode undangan? Periksa nama toko sebelum menyetujui.</p>
                    <form action="{{ route('network.preview') }}" method="POST" class="reseller-inline mt-auto">
                        @csrf
                        <label class="reseller-field"><span class="sr-only">Kode undangan</span>
                            <input name="partner_code" type="text" autocomplete="off" placeholder="Kode undangan" required minlength="16" maxlength="16" spellcheck="false" autocapitalize="characters">
                        </label>
                        <button type="submit" class="sks-primary">Periksa kode</button>
                    </form>
                @endif
            </section>
        </div>
        <section class="member-card reseller-stack">
            <div class="reseller-bar">
                <x-tool-heading icon="people" title="Downline saya"><span class="reseller-pill">{{ $children->total() }} toko</span></x-tool-heading>
                <form method="GET" class="reseller-inline">
                    <label class="reseller-field"><span class="sr-only">Nama toko atau ID</span><input type="search" name="q" value="{{ request('q') }}" placeholder="Nama toko atau ID" maxlength="60"></label>
                    <button class="sks-secondary" type="submit">Cari</button>
                    @if (request()->filled('q'))<a class="reseller-link" href="{{ route('network.index') }}">Reset</a>@endif
                </form>
            </div>
            <ul class="reseller-list">
                @forelse ($children as $child)
                    @php($active = $child->status === 'active' && $child->verified_at)
                    <li>
                        <div class="reseller-identity">
                            <span class="sks-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($child->store_name ?: 'M',0,1)) }}</span>
                            <div><strong>{{ \App\Services\MemberNetwork::label($child) }}</strong><small>Terhubung {{ \Illuminate\Support\Carbon::parse($child->joined_at)->timezone('Asia/Jakarta')->format('d/m/Y') }}</small></div>
                        </div>
                        <span class="reseller-pill {{ $active ? 'is-good' : '' }}">{{ $active ? 'Aktif' : 'Belum tersedia' }}</span>
                        @if ($active && $canSend)
                            <div class="reseller-choices">
                                <a class="sks-secondary" href="{{ route('vouchers.create', ['penerima' => $child->id]) }}">Buat voucher</a>
                                <a class="sks-primary" href="{{ route('transfers.index', ['penerima' => $child->id]) }}">Transfer</a>
                            </div>
                        @endif
                    </li>
                @empty
                    <li class="reseller-note">{{ request()->filled('q') ? 'Toko tidak ditemukan. Coba nama atau ID lain.' : 'Belum ada downline yang terhubung.' }}</li>
                @endforelse
            </ul>
            {{ $children->links() }}
        </section>
    </x-member-page>
</x-app-layout>
