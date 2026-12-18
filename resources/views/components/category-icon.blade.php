@props(['type', 'size' => 48])
<img src="{{ asset('images/sakustok/services/'.$type.'.svg') }}" alt="" width="{{ $size }}" height="{{ $size }}" {{ $attributes }} />
