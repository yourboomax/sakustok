<section x-cloak x-show="chosen?.price_unit" x-ref="terms" class="scroll-mt-24 space-y-4 rounded-xl border border-indigo-200 bg-indigo-50/60 p-4 text-sm text-indigo-950" aria-labelledby="layanan-terpilih">
    <div>
        <h3 id="layanan-terpilih" class="break-words font-bold" x-text="chosen?.title"></h3>
        <p class="mt-1" x-text="chosen?.variant.facts['Contoh tujuan']"></p>
    </div>
    <template x-if="field">
        <label class="block font-semibold">
            <span x-text="field.label"></span>
            <span class="mt-1 block font-normal" x-text="field.help"></span>
            <textarea x-ref="extra" x-model="extra" name="extra_data" autocomplete="off" spellcheck="false" required
                maxlength="{{ \App\Support\SocialInput::MAX_LENGTH }}" :rows="field.multiline ? 4 : 1"
                class="mt-2 block min-h-11 w-full rounded-lg border-slate-300 text-base font-normal text-slate-900"></textarea>
        </label>
    </template>
    <div class="grid gap-3 sm:grid-cols-2 sm:items-end">
        <label class="block font-semibold">Jumlah pesanan
            <span class="mt-1 block font-normal" x-text="chosen?.variant.summary"></span>
            <input type="text" x-ref="units" name="quantity" inputmode="numeric" pattern="[1-9][0-9]{0,9}" maxlength="10" required
                :disabled="!chosen?.price_unit" :readonly="field?.one_line_per_unit === true" :placeholder="chosen?.min_qty"
                :value="field?.one_line_per_unit ? quantity : units" @input="units = $event.target.value"
                class="mt-2 min-h-11 w-full rounded-lg border-slate-300 text-base font-normal text-slate-900 read-only:bg-slate-100">
        </label>
        <div class="space-y-1 sm:text-right">
            <span x-text="chosen ? 'Rp' + format(chosen.price) + ' per 1.000' : ''"></span>
            <strong class="block text-lg tabular-nums" aria-live="polite" x-text="total ? 'Total Rp' + format(total) : 'Total —'"></strong>
        </div>
    </div>
    <p x-show="problem" x-text="problem" role="status" class="font-medium text-amber-900"></p>
    <p>Total dibulatkan ke atas dalam rupiah. Jangan masukkan kata sandi atau kode OTP.</p>
</section>
