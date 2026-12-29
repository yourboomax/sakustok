@props(['days'])
@php
    $states = ['success' => 'Berhasil', 'pending' => 'Diproses', 'failed' => 'Gagal'];
    $peak = max(1, ...array_column($days, 'total'));
    // Bulatkan batas atas ke angka yang mudah dibaca dan selalu bisa dibagi dua.
    $step = 10 ** max(0, strlen((string) $peak) - 1);
    $top = max(2, (int) (ceil($peak / $step * 2) / 2 * $step));
    $top += $top % 2;
    $number = static fn (int $value) => number_format($value, 0, ',', '.');
@endphp
<figure class="admin-trend">
    <figcaption class="flex flex-wrap items-center justify-between gap-2">
        <span class="text-sm text-slate-600">Jumlah pesanan per hari, menurut tanggal dibuat (WIB)</span>
        <span class="admin-legend">@foreach ($states as $key => $label)<span><i data-state="{{ $key }}"></i>{{ $label }}</span>@endforeach</span>
    </figcaption>
    <div class="admin-plot" aria-hidden="true">
        <div class="admin-axis"><span>{{ $number($top) }}</span><span>{{ $number(intdiv($top, 2)) }}</span><span>0</span></div>
        <div class="admin-bars">
            @foreach ($days as $day)
                <div class="admin-bar">
                    <div class="admin-stack">
                        @foreach (['failed', 'pending', 'success'] as $state)
                            @if ($day['counts'][$state])<span data-state="{{ $state }}" style="height: {{ round($day['counts'][$state] / $top * 100, 2) }}%"></span>@endif
                        @endforeach
                    </div>
                    <small @class(['font-bold' => $loop->last])>{{ $day['day']->format('d/m') }}</small>
                    <div class="admin-tip">
                        <strong>{{ $day['day']->locale('id')->translatedFormat('l, d M') }}</strong>
                        @foreach ($states as $key => $label)<span><i data-state="{{ $key }}"></i>{{ $label }}<b>{{ $number($day['counts'][$key]) }}</b></span>@endforeach
                        <span>Nilai berhasil<b>Rp{{ $number($day['sales']) }}</b></span>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
    {{-- Tabel mengabaikan lebar 1px dari sr-only, jadi yang disembunyikan adalah pembungkusnya. --}}
    <div class="sr-only"><table>
        <caption>Pesanan 14 hari terakhir</caption>
        <thead><tr><th scope="col">Tanggal</th>@foreach ($states as $label)<th scope="col">{{ $label }}</th>@endforeach<th scope="col">Nilai berhasil</th></tr></thead>
        <tbody>
            @foreach ($days as $day)
                <tr><th scope="row">{{ $day['day']->format('d/m/Y') }}</th>@foreach (array_keys($states) as $state)<td>{{ $day['counts'][$state] }}</td>@endforeach<td>Rp{{ $number($day['sales']) }}</td></tr>
            @endforeach
        </tbody>
    </table></div>
</figure>
