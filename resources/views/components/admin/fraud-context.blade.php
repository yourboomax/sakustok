@props(['scope'])
@php
    $alert = $scope->alert;
    $subject = ['api' => 'Catatan API', 'security' => 'Kejadian', 'transaction' => 'Transaksi', 'deposit' => 'Deposit', 'member' => 'Akun'][$alert->subject_type];
@endphp
<dl class="grid gap-4 break-words text-sm sm:grid-cols-2">
    <div>
        <dt class="text-slate-600">Subjek</dt>
        <dd class="font-semibold">{{ $subject }} #{{ $alert->subject_id }}</dd>
    </div>
    @if ($alert->ip)
        <div><dt class="text-slate-600">Alamat IP</dt><dd class="font-semibold">{{ $alert->ip }}</dd></div>
    @endif
    @if ($alert->user_id && $alert->subject_type !== 'member')
        <div><dt class="text-slate-600">Akun</dt><dd class="font-semibold">#{{ $alert->user_id }}</dd></div>
    @endif
    <div class="sm:col-span-2">
        <dt class="text-slate-600">{{ $scope->start ? 'Rentang kejadian' : 'Bukti terakhir' }}</dt>
        <dd class="font-semibold">@if ($scope->start){{ $scope->start->format('d/m/Y H:i:s') }} – @endif{{ $scope->end->format('d/m/Y H:i:s') }} WIB</dd>
    </div>
</dl>
