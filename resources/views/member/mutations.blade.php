@php($types = \App\Models\BalanceMutation::LABELS)
<x-app-layout title="Mutasi saldo">
    <x-member-page heading="Mutasi saldo" description="Setiap perubahan saldo tercatat di sini beserta saldo akhirnya.">
        <x-slot:actions>
            @can('reseller')<a class="sks-secondary" href="{{ route('tools.balance') }}"><x-sks-icon name="bell" size="17" />Pengingat saldo</a>@endcan
            <span class="inline-flex min-h-11 items-center rounded-xl bg-white px-4 text-sm font-semibold ring-1 ring-indigo-100">Saldo <strong class="ml-2 tabular-nums">Rp{{ number_format($balance, 0, ',', '.') }}</strong></span>
        </x-slot:actions>
        <nav aria-label="Jenis mutasi" class="mutation-types">
            <a href="{{ route('mutations.index') }}" @class(['min-h-11 rounded-xl px-4 py-3 text-sm font-semibold', 'bg-indigo-700 text-white' => ! request('type'), 'bg-white text-indigo-800 ring-1 ring-indigo-100' => request('type')])>Semua</a>
            @foreach ($types as $key => $label)
                <a href="{{ route('mutations.index', ['type' => $key]) }}" @class(['min-h-11 rounded-xl px-4 py-3 text-sm font-semibold', 'bg-indigo-700 text-white' => request('type') === $key, 'bg-white text-indigo-800 ring-1 ring-indigo-100' => request('type') !== $key])>{{ $label }}</a>
            @endforeach
        </nav>
        <section class="member-card">
            <div class="mutation-list divide-y text-sm">
                <div class="hidden grid-cols-[1.2fr_1.2fr_1fr_1fr] gap-3 py-2 text-xs font-bold uppercase tracking-wide text-slate-500 md:grid">
                    <span>Tanggal</span><span>Keterangan</span><span class="text-right">Nominal</span><span class="text-right">Saldo akhir</span>
                </div>
                @forelse ($mutations as $mutation)
                    <div class="grid grid-cols-2 gap-x-3 gap-y-1 py-3 md:grid-cols-[1.2fr_1.2fr_1fr_1fr] md:items-center">
                        <span class="text-slate-600">{{ $mutation->created_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</span>
                        <span class="min-w-0 break-words font-semibold">{{ $types[$mutation->type] ?? $mutation->type }}@if ($mutation->note)<span class="block text-xs font-normal text-slate-600">{{ $mutation->note }}</span>@endif</span>
                        <strong @class(['tabular-nums md:text-right', 'text-teal-800' => $mutation->amount > 0, 'text-rose-800' => $mutation->amount < 0])>{{ $mutation->amount > 0 ? '+' : '−' }}Rp{{ number_format(abs($mutation->amount), 0, ',', '.') }}</strong>
                        <span class="tabular-nums text-slate-700 md:text-right">Rp{{ number_format($mutation->balance_after, 0, ',', '.') }}</span>
                    </div>
                @empty
                    <p class="py-4 text-slate-600">Belum ada mutasi saldo.</p>
                @endforelse
            </div>
            {{ $mutations->links() }}
        </section>
    </x-member-page>
</x-app-layout>
