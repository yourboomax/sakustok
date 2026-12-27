<x-app-layout title="Data produk digital">
    <x-member-page heading="Data produk digital" :description="$order->ref_id.' · '.($order->product?->name ?? $order->sku)">
        <x-slot:actions>
            <a href="{{ route('orders.show', $order) }}" class="sks-secondary">Kembali ke pesanan</a>
        </x-slot:actions>
        <p class="rounded-xl bg-amber-50 p-4 text-sm leading-6 text-amber-950">Data ini tidak disimpan di SakuStok. Setelah halaman ditutup, buka lagi dari detail pesanan bila diperlukan. Jangan kirim data ini lewat tiket bantuan.</p>
        @forelse ($accounts as $account)
            <section class="member-card space-y-4">
                <h2 class="text-lg font-bold">Akun {{ $loop->iteration }}</h2>
                <dl class="grid gap-4 text-sm sm:grid-cols-2">
                    @foreach (['username' => 'Username atau email', 'password' => 'Kata sandi', 'code' => 'Kode'] as $field => $label)
                        @if (filled($account[$field]))
                            <div class="min-w-0">
                                <dt class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</dt>
                                <dd class="mt-1 break-all"><x-share-code :code="$account[$field]" :label="'Salin '.mb_strtolower($label)" /></dd>
                            </div>
                        @endif
                    @endforeach
                </dl>
                @if (filled($account['notes']))
                    <p class="whitespace-pre-line break-words rounded-xl bg-slate-50 p-4 text-sm text-slate-700">{{ $account['notes'] }}</p>
                @endif
            </section>
        @empty
            <p class="member-card text-sm leading-6 text-slate-700">Produk ini dikirim langsung ke {{ $order->destination }}, misalnya berupa undangan email. Tidak ada data akun yang perlu disalin.</p>
        @endforelse
    </x-member-page>
</x-app-layout>
