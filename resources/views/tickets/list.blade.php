@php($prefix = $admin ? 'admin.tickets.' : 'tickets.')
<section class="member-card reseller-stack">
    <div class="reseller-bar">
        <x-tool-heading icon="chat" :title="$admin ? 'Kotak masuk' : 'Percakapan saya'" />
        <form method="GET" action="{{ route($prefix.'index') }}" class="reseller-inline">
            <label class="reseller-field">
                <span class="sr-only">Filter topik</span>
                <select name="topic">
                    <option value="">Semua topik</option>
                    @foreach (\App\Models\MemberTicket::TOPICS as $key => $title)
                        <option value="{{ $key }}" @selected(request('topic') === $key)>{{ $title }}</option>
                    @endforeach
                </select>
            </label>
            @if (request('status'))<input type="hidden" name="status" value="{{ request('status') }}">@endif
            <button class="sks-secondary">Tampilkan</button>
        </form>
    </div>
    <nav class="sks-groups reseller-tabs" aria-label="Status tiket">
        <a href="{{ route($prefix.'index', request()->only('topic')) }}" @if (! request('status')) aria-current="page" @endif>Semua · {{ $counts->sum() }}</a>
        @foreach (\App\Models\MemberTicket::STATES as $state => $label)
            <a href="{{ route($prefix.'index', ['topic' => request('topic'), 'status' => $state]) }}" @if (request('status') === $state) aria-current="page" @endif>
                {{ $label }} · {{ $counts->get($state, 0) }}
            </a>
        @endforeach
    </nav>
    <ul class="reseller-list">
        @forelse ($tickets as $item)
            <li>
                <div class="reseller-identity">
                    <div>
                        <small>{{ $item->reference() }} · {{ \App\Models\MemberTicket::TOPICS[$item->topic] }} @if ($admin) · #{{ $item->user_id }} @endif</small>
                        <a class="mt-1 block font-bold text-indigo-800 hover:underline" href="{{ route($prefix.'show', $item->id) }}">{{ $item->subject }}</a>
                        <small>{{ $item->updated_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</small>
                    </div>
                </div>
                <div class="reseller-receipt">
                    <span class="reseller-pill {{ $item->status === ($admin ? 'open' : 'answered') ? 'is-good' : '' }}">{{ \App\Models\MemberTicket::STATES[$item->status] }}</span>
                    <a href="{{ route($prefix.'show', $item->id) }}" class="sks-secondary">Buka<span class="sr-only"> {{ $item->reference() }}</span></a>
                </div>
            </li>
        @empty
            <li class="reseller-note">Belum ada tiket pada pilihan ini.</li>
        @endforelse
    </ul>
    {{ $tickets->links() }}
</section>
