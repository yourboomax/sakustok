@props(['value'])
@php($label = ['submitted' => 'Bukti diterima', 'pending' => 'Diproses', 'success' => 'Berhasil', 'failed' => 'Gagal', 'unpaid' => 'Menunggu bayar', 'paid' => 'Dibayar', 'review' => 'Dalam tinjauan', 'expired' => 'Kedaluwarsa', 'active' => 'Tersedia', 'inactive' => 'Tidak Aktif', 'disturbed' => 'Gangguan'][$value] ?? $value)
<span @class([
    'inline-flex rounded-lg px-2 py-1 text-xs font-semibold',
    'bg-teal-50 text-teal-900' => in_array($value, ['success', 'paid', 'active'], true),
    'bg-amber-50 text-amber-900' => in_array($value, ['pending', 'unpaid', 'review', 'submitted'], true),
    'bg-rose-50 text-rose-900' => in_array($value, ['failed', 'disturbed'], true),
    'bg-slate-100 text-slate-700' => in_array($value, ['expired', 'inactive'], true),
])>{{ $label }}</span>
