@props(['amounts'])
<form action="{{ route('tripay.sandbox.review') }}" method="POST" class="space-y-5">
    @csrf
    <fieldset>
        <legend class="fund-label">Pilih nominal</legend>
        <div class="mt-3 grid gap-2 sm:grid-cols-3">
            @foreach ($amounts as $amount)
                <label class="flex min-h-12 cursor-pointer items-center gap-2 rounded-xl border border-slate-300 px-3 font-bold tabular-nums has-[:checked]:border-indigo-600 has-[:checked]:bg-indigo-50 has-[:checked]:text-indigo-900">
                    <input type="radio" name="amount" value="{{ $amount }}" @checked($loop->first) class="text-indigo-700 focus:ring-indigo-500">
                    Rp{{ number_format($amount, 0, ',', '.') }}
                </label>
            @endforeach
        </div>
    </fieldset>
    <button class="sks-primary w-full" type="submit">Periksa rincian</button>
</form>
