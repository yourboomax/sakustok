<x-admin.layout title="Detail member">
    <x-admin.card :title="$member->name">
        <p class="break-all">{{ $member->email }} · {{ $member->hasVerifiedEmail() ? 'Email terverifikasi' : 'Belum verifikasi' }}</p>
        <p>WhatsApp <span class="font-semibold">{{ $member->whatsapp ? '+'.$member->whatsapp : 'Belum diisi' }}</span></p>
        <x-admin.status :value="$member->status" />
        <p class="text-2xl font-bold">Rp{{ number_format($member->balance?->amount ?? 0, 0, ',', '.') }}</p>
        <a href="{{ route('admin.members.edit', $member) }}" class="inline-flex min-h-11 items-center rounded-xl bg-indigo-700 px-4 text-sm font-bold text-white hover:bg-indigo-800">Edit member</a>
    </x-admin.card>
    <div class="grid gap-5 xl:grid-cols-2">
        @foreach (['adjust' => 'Ajukan koreksi saldo', ($member->isFrozen() ? 'unfreeze' : 'freeze') => ($member->isFrozen() ? 'Aktifkan member' : 'Bekukan member')] as $action => $title)
            <x-admin.card :title="$title">
                <form method="POST" action="{{ route('admin.members.update', $member) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="action" value="{{ $action }}">
                    @if ($action === 'adjust')
                        <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                        <x-admin.field name="amount" type="number" label="Rupiah (negatif untuk mengurangi)" min="-1000000000" max="1000000000" />
                        <p class="text-sm text-slate-600">Saldo baru berubah setelah admin lain menyetujui di halaman Persetujuan.</p>
                        <x-admin.field name="otp" label="Kode autentikator" inputmode="numeric" autocomplete="one-time-code" />
                    @else
                        <p class="text-sm text-slate-600">Pembekuan memblokir transaksi, deposit baru, dan akses API tanpa mengubah saldo.</p>
                    @endif
                    <x-admin.field name="reason" label="Alasan wajib" minlength="5" maxlength="200" />
                    <x-admin.field name="password" label="Kata sandi admin" type="password" />
                    <x-admin.button>{{ $title }}</x-admin.button>
                </form>
            </x-admin.card>
        @endforeach
    </div>
    <div class="grid gap-5 xl:grid-cols-2">
        <x-ledger title="Mutasi saldo" :entries="$mutations" />
        <x-ledger title="Deposit terakhir" :entries="$deposits" />
    </div>
    {{ $mutations->links() }}
    <x-admin.card title="Transaksi terakhir"><x-admin.orders :orders="$orders" /></x-admin.card>
</x-admin.layout>
