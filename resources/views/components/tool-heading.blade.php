@props(['icon','title'])
<div class="reseller-heading">
    <span aria-hidden="true"><x-sks-icon :name="$icon" size="20" /></span>
    <h2>{{ $title }}</h2>
    {{ $slot }}
</div>
