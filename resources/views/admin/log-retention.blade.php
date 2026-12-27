<x-admin.layout title="Retensi log">
    <x-admin.card title="Masa simpan dalam hari">
        <p class="text-sm text-slate-600">Setiap hari pukul 02.30 WIB, sistem menghapus log yang lebih tua dari batas berikut. Batas minimum 7 hari. Mengurangi masa simpan dapat menghapus data secara permanen pada jadwal berikutnya.</p>
        <p class="mt-2 text-sm text-slate-600">Log audit, mutasi saldo, webhook yang belum terkirim, dan riwayat sinkronisasi yang masih dirujuk penawaran katalog tetap disimpan.</p>
        <form method="POST" action="{{ route('admin.retention.update') }}" class="mt-4 grid items-end gap-4 sm:grid-cols-2">
            @csrf
            @foreach ([
                'api_logs' => 'Permintaan API',
                'security_events' => 'Peristiwa keamanan',
                'catalog_syncs' => 'Sinkronisasi katalog',
                'catalog_changes' => 'Update layanan member',
                'webhook_deliveries' => 'Webhook sejak terkirim',
                'failed_jobs' => 'Pekerjaan antrean sejak gagal',
            ] as $table => $label)
                <x-admin.field name="days[{{ $table }}]" :label="$label" type="number" min="7" max="365000" :value="old('days.'.$table, $days[$table])" />
            @endforeach
            <x-admin.field name="reason" label="Alasan perubahan" minlength="5" maxlength="200" :value="old('reason')" />
            <x-admin.field name="password" label="Kata sandi admin" type="password" />
            <x-admin.button>Simpan retensi log</x-admin.button>
        </form>
    </x-admin.card>
</x-admin.layout>
