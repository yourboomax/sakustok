@props(['ids', 'submitted' => []])
@if ($ids)
    <div class="fund-watch"
         x-data="depositTracker(@js(route('deposits.status')), @js(array_values($ids)), false, @js(array_values($submitted)))"
         @visibilitychange.document="document.hidden ? pause() : check()"
         @pagehide.window="pause()" @pageshow.window="if ($event.persisted) check()"
         @online.window="check()">
        <div class="min-w-0">
            <p role="status" class="flex items-center gap-2 font-bold">
                <span aria-hidden="true" class="fund-indicator" :class="{ 'fund-offline': message }"></span>
                <span x-text="message || 'Status diperbarui otomatis'">Periksa status pembayaran</span>
            </p>
            <p x-cloak x-show="!message && last" class="mt-1 text-xs">Terakhir dicek <span x-text="last"></span></p>
        </div>
        <a href="{{ url()->full() }}" class="sks-secondary shrink-0" @click="if (!halted) { $event.preventDefault(); check() }"
           :aria-disabled="checking" x-text="checking ? 'Memeriksa…' : 'Cek status'">Cek status</a>
    </div>
@endif
