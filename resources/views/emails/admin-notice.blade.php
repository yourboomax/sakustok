<x-notice-mail :title="$item['title']">
    <p>{{ $item['reference'] }} @if ($item['value'])· <strong>{{ $item['value'] }}</strong> @endif· {{ $item['time'] }}</p>
    <p>Untuk melihat rinciannya, masuk melalui alamat pribadi admin lalu buka lonceng notifikasi di panel SakuStok.</p>
    <p style="font-size:14px;color:#475569">Anda dapat mengubah jenis email yang diterima di menu Pengguna admin.</p>
</x-notice-mail>
