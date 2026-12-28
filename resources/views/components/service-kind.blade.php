@props(['services', 'service', 'form' => null])
<label class="variant-kind">Jenis layanan
    <select class="select-control" name="tipe" @if ($form) form="{{ $form }}" @endif>
        <option value="">Semua jenis</option>
        @foreach ($services as $key => $count)
            <option value="{{ $key }}" @selected($service === $key)>{{ \App\Support\SocialService::TYPES[$key] }} ({{ number_format($count, 0, ',', '.') }})</option>
        @endforeach
    </select>
</label>
