@props(['value'])
<span @class(['inline-flex rounded-full px-3 py-1 text-xs font-bold', 'bg-emerald-50 text-emerald-900' => in_array($value, ['paid', 'active', 'success']), 'bg-amber-50 text-amber-950' => in_array($value, ['unpaid', 'pending']), 'bg-rose-50 text-rose-900' => in_array($value, ['failed', 'expired', 'frozen', 'inactive', 'disturbed'])])>
    {{ ['paid' => 'Lunas', 'unpaid' => 'Belum dibayar', 'expired' => 'Kedaluwarsa', 'active' => 'Aktif', 'inactive' => 'Nonaktif', 'disturbed' => 'Gangguan', 'frozen' => 'Dibekukan', 'success' => 'Berhasil', 'pending' => 'Diproses', 'failed' => 'Gagal'][$value] ?? $value }}
</span>
