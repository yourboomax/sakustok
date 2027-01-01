<x-admin.layout title="Company">
    <x-admin.card title="Kontak di halaman publik">
        <p class="text-sm text-slate-600">Masukkan hanya kontak bisnis yang boleh ditampilkan. Biarkan kosong untuk mengarahkan pengunjung ke formulir.</p>
        <form method="POST" action="{{ route('admin.company') }}" class="grid items-end gap-4 md:grid-cols-2">
            @csrf
            <x-admin.field label="Alamat" name="address" :value="$company['address'] ?? ''" :required="false" />
            <x-admin.field label="Telepon bantuan" name="hotline" type="tel" :value="$company['hotline'] ?? ''" :required="false" />
            <x-admin.field label="Email bantuan" name="support_email" type="email" :value="$company['support_email'] ?? ''" :required="false" />
            <x-admin.field label="WhatsApp Support" name="support_whatsapp" type="tel" placeholder="081234567890" :value="$company['support_whatsapp'] ?? ''" :required="false" />
            <x-admin.button>Simpan kontak publik</x-admin.button>
        </form>
    </x-admin.card>
    <x-admin.card title="Pesan pengunjung">
        @forelse ($messages as $message)
            <article class="space-y-2 break-words border-t pt-4 text-sm">
                <p><strong>{{ $message->name }}</strong> · {{ $message->email }} · {{ \Illuminate\Support\Carbon::parse($message->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</p>
                <p class="whitespace-pre-wrap">{{ $message->message }}</p>
                @if ($message->handled_at)<strong class="text-teal-800">Sudah ditangani</strong>
                @else<form method="POST" action="{{ route('admin.moderate', ['handled', $message->id]) }}">@csrf<x-admin.button>Tandai sudah ditangani</x-admin.button></form>@endif
            </article>
        @empty<p>Belum ada pesan masuk.</p>@endforelse
        {{ $messages->links() }}
    </x-admin.card>
    <x-admin.card title="Moderasi testimoni">
        @forelse ($reviews as $review)
            <div class="space-y-2 break-words border-t pt-4 text-sm">
                <strong>{{ $review->display_name }} · Member #{{ $review->user_id }}</strong>
                <p>{{ $review->quote }}</p>
                <form method="POST" action="{{ route('admin.moderate', [$review->published ? 'hide' : 'publish', $review->id]) }}">@csrf<x-admin.button>{{ $review->published ? 'Sembunyikan' : 'Publikasikan' }}</x-admin.button></form>
            </div>
        @empty<p>Belum ada ulasan.</p>@endforelse
        {{ $reviews->links() }}
    </x-admin.card>
    <x-admin.card title="Pendaftar newsletter">
        @forelse ($subscribers as $subscriber)
            <form method="POST" action="{{ route('admin.moderate', ['unsubscribe', $subscriber->id]) }}" class="flex flex-wrap items-center justify-between gap-2 border-t pt-3 text-sm">
                @csrf<span class="break-all">{{ $subscriber->email }}</span>
                <button class="min-h-11 font-semibold text-rose-800" x-data x-on:click="if (! confirm('Hentikan langganan alamat ini?')) $event.preventDefault()">Hentikan langganan</button>
            </form>
        @empty<p>Belum ada pendaftar.</p>@endforelse
        {{ $subscribers->links() }}
    </x-admin.card>
</x-admin.layout>
