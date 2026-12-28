@props(['groups', 'held', 'selected'])
<div class="fund-options">
    @foreach ($groups as $group => $options)
        <fieldset>
            <legend class="fund-label">
                <x-sks-icon :name="match ($group) { 'QRIS' => 'qr', 'Gerai' => 'order', 'Dompet digital', 'Binance Pay' => 'wallet', default => 'bank' }" size="17" />
                {{ $group }}
            </legend>
            <div class="fund-channel-list">
                @foreach ($options as $code => $label)
                    <label>
                        <input type="radio" name="method" value="{{ $code }}" x-model="method" @checked($code === $selected) required>
                        <span>{{ Str::before($label, ' Virtual Account') }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endforeach
    @if ($held)
        <fieldset>
            <legend class="fund-label"><x-sks-icon name="qr" size="17" />QRIS sementara tidak tersedia</legend>
            <div class="fund-channel-list">
                @foreach ($held as $code => $label)
                    <label class="fund-channel-held">
                        <input type="radio" name="method" value="{{ $code }}" disabled>
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>
            <p class="fund-caption mt-2">Biaya QRIS masih perlu disesuaikan oleh pengelola. Silakan pilih metode lain.</p>
        </fieldset>
    @endif
</div>
