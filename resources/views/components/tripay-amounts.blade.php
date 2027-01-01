@props(['amounts', 'channels'])
@if (empty($channels))
    <p class="fund-caption" role="status">Metode pembayaran TriPay belum tersedia. Muat ulang halaman untuk memeriksa kembali.</p>
    <a class="sks-secondary w-full" href="{{ url()->current() }}">Muat ulang</a>
@else
@php
    $first = $channels[array_key_first($channels)];
    $initial = is_string(old('method')) && isset($channels[old('method')]) ? $channels[old('method')] : $first;
    $initialAmount = in_array((int) old('amount'), $initial['amounts'], true) ? (int) old('amount') : $initial['amounts'][0];
@endphp
<form action="{{ route('tripay.sandbox.review') }}" method="POST" class="space-y-5"
      x-data="{ channels: @js($channels), method: @js($initial['code']), amount: {{ $initialAmount }}, busy: false }"
      x-effect="$dispatch('tripay-choice', { label: channels[method].label, nominal: amount })"
      @submit="busy ? $event.preventDefault() : busy = true" @pageshow.window="busy = false">
    @csrf
    <fieldset>
        <legend class="fund-label">Pilih metode pembayaran</legend>
        <div class="mt-3 grid gap-2">
            @foreach ($channels as $channel)
                <label class="flex min-h-14 cursor-pointer items-center gap-3 rounded-xl border border-slate-300 px-3 py-2 text-sm font-bold transition-colors hover:border-indigo-400 has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50 has-[:checked]:text-indigo-900">
                    <span class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-white text-indigo-700 ring-1 ring-slate-200">
                        <x-sks-icon :name="$channel['kind']" size="21" />
                    </span>
                    <span class="min-w-0 flex-1 break-words">{{ $channel['label'] }}</span>
                    <input type="radio" name="method" required value="{{ $channel['code'] }}" @checked($channel['code'] === $initial['code'])
                           x-model="method" @change="const options = channels[$event.target.value].amounts; if (!options.includes(amount)) amount = options[0]"
                           class="shrink-0 text-indigo-700 focus:ring-indigo-500">
                </label>
            @endforeach
        </div>
    </fieldset>
    <fieldset>
        <legend class="fund-label">Pilih nominal</legend>
        <div class="mt-3 grid gap-2 sm:grid-cols-3">
            @foreach ($amounts as $amount)
                <label class="flex min-h-12 cursor-pointer items-center gap-2 rounded-xl border border-slate-300 px-3 font-bold tabular-nums has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50 has-[:checked]:text-indigo-900 has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-50">
                    <input type="radio" name="amount" required value="{{ $amount }}" @checked($amount === $initialAmount)
                           x-model.number="amount" :disabled="!channels[method].amounts.includes({{ $amount }})" class="text-indigo-700 focus:ring-indigo-500">
                    Rp{{ number_format($amount, 0, ',', '.') }}
                </label>
            @endforeach
        </div>
    </fieldset>
    <button class="sks-primary w-full" type="submit" :disabled="busy" x-text="busy ? 'Memeriksa…' : 'Periksa rincian'">Periksa rincian</button>
</form>
@endif
