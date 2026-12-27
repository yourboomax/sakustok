@php($prefix = $admin ? 'admin.tickets.' : 'tickets.')
<section class="member-card reseller-stack">
    <div class="reseller-bar">
        <div>
            <p class="reseller-note">{{ \App\Models\MemberTicket::TOPICS[$ticket->topic] }}</p>
            <h2 class="mt-1 text-lg">{{ $ticket->subject }}</h2>
        </div>
        <span class="reseller-pill">{{ \App\Models\MemberTicket::STATES[$ticket->status] }}</span>
    </div>
    @if ($reference || $admin)
        <div class="reseller-bar">
            @if ($admin)<a class="reseller-link" href="{{ route('admin.members.show', $ticket->user_id) }}">Member #{{ $ticket->user_id }}</a>@endif
            @if ($reference)
                <a class="reseller-link" href="{{ $ticket->transaction_id ? route($admin ? 'admin.transactions.show' : 'orders.show', $ticket->transaction_id) : ($admin ? route('admin.deposits.index', ['q' => $reference]) : route('deposits.history')) }}">{{ $reference }}</a>
            @endif
        </div>
    @endif
    @if ($messages->hasPages()){{ $messages->links() }}@endif
    <ol class="ticket-thread">
        @foreach ($messages as $message)
            @php($mine = (bool) $message->by_admin === $admin)
            <li @class(['ticket-mine' => $mine])>
                <div>
                    <strong>{{ $mine ? 'Anda' : ($admin ? 'Member' : 'Admin SakuStok') }}</strong>
                    <span>{{ \Illuminate\Support\Carbon::parse($message->created_at)->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</span>
                </div>
                <p>{{ $message->body }}</p>
            </li>
        @endforeach
    </ol>
    @if ($ticket->status !== 'closed')
        <form method="POST" action="{{ route($prefix.'reply', $ticket->id) }}" class="reseller-stack" x-data="submitState" @submit="begin">
            @csrf
            <input type="hidden" name="request_id" value="{{ $requestId }}">
            <label class="reseller-field">Balasan
                <textarea name="body" rows="3" required maxlength="3000" placeholder="Tulis balasan Anda"></textarea>
            </label>
            <div class="reseller-bar">
                <p class="reseller-note">Jangan sertakan kata sandi, kunci API, PIN, atau kode verifikasi.</p>
                <button class="sks-primary" :disabled="submitting">Kirim balasan</button>
            </div>
        </form>
        <details>
            <summary class="reseller-link">Tutup tiket</summary>
            <form method="POST" action="{{ route($prefix.'close', $ticket->id) }}" class="reseller-bar">
                @csrf @method('PATCH')
                <p class="reseller-note">Tiket yang ditutup tidak bisa dibalas lagi. Menutup tiket tidak mengubah saldo atau status pesanan.</p>
                <button class="sks-secondary">Ya, tutup tiket</button>
            </form>
        </details>
    @else
        <p class="reseller-note">Tiket sudah ditutup. Riwayat percakapan tetap dapat dibaca.</p>
        @unless ($admin)<a class="reseller-link" href="{{ route('tickets.create') }}">Buat tiket baru</a>@endunless
    @endif
</section>
