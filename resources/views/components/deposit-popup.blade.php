<dialog class="fund-popup" data-deposit-popup x-data="depositPopup" aria-labelledby="deposit-popup-title"
        @deposit-open.window="openBill($event.detail)" @deposit-resume.window="resume($event.detail)"
        @deposit-result="finish($event.detail)" @close="closeBill()">
    <div class="fund-popup-body">
        <button class="fund-close" type="button" aria-label="Tutup tagihan" autofocus @click="$root.close()">
            <x-sks-icon name="plus" class="rotate-45" size="22" />
        </button>
        <h2 id="deposit-popup-title" x-text="title" aria-live="polite">Tagihan deposit</h2>
        <p x-show="loading" role="status" class="fund-caption">Memeriksa data pembayaran…</p>
        <p x-show="error" x-text="error" class="fund-caption" role="alert"></p>
        <p x-show="bill" class="fund-ref" x-text="bill?.reference"></p>
        <template x-if="bill?.state === 'unpaid'">
            <div class="fund-pending" x-data="depositTracker(@js(route('deposits.status')), [bill.id], true)"
                 @visibilitychange.document="document.hidden ? pause() : check()"
                 @online.window="check()" @pagehide.window="pause()" @pageshow.window="if ($event.persisted) check()">
                <template x-if="bill.binance && remaining">
                    <x-binance-proof />
                </template>
                <template x-if="bill.payment && remaining && bill.kind === 'qr'">
                    <div class="fund-qr" x-data="paymentCode" x-init="draw(bill.payment)">
                        <canvas x-ref="canvas" x-show="ready" role="img" aria-label="Kode pembayaran untuk tagihan ini"></canvas>
                        <p x-show="!ready && !failed" class="fund-caption" role="status">Menyiapkan kode…</p>
                        <p x-show="failed" role="alert">Kode belum bisa ditampilkan. Buka lagi tagihan dari riwayat.</p>
                        <button type="button" x-show="ready" class="fund-save" @click="download()" x-text="'Unduh ' + bill.method">Unduh kode</button>
                    </div>
                </template>
                <template x-if="bill.payment && remaining && bill.kind === 'wallet'">
                    <div class="fund-wallet">
                        <p class="fund-caption" x-show="bill.method === 'OVO'">Periksa notifikasi di aplikasi OVO. Jika sudah membayar, tunggu konfirmasi.</p>
                        <p class="fund-caption" x-show="bill.method === 'ShopeePay'">Lanjutkan dari ponsel dengan aplikasi Shopee.</p>
                        <a :href="bill.payment" class="sks-primary w-full" target="_blank" rel="noopener noreferrer">Lanjut ke TriPay</a>
                    </div>
                </template>
                <template x-if="bill.payment && remaining && ['va', 'store'].includes(bill.kind)">
                    <div class="fund-va" x-data="paymentCode">
                        <label for="popup-account" x-text="bill.kind === 'store' ? 'Kode bayar ' + bill.method : bill.method"></label>
                        <div class="flex min-w-0 gap-2">
                            <input readonly id="popup-account" x-ref="account" :value="bill.payment"
                                   class="min-w-0 flex-1 rounded-xl border-slate-300 font-mono text-base">
                            <button type="button" class="sks-secondary" @click="copy()" x-text="copied ? 'Disalin' : 'Salin'">Salin</button>
                        </div>
                        <p x-show="failed" role="status">Nomor sudah dipilih. Gunakan menu salin pada perangkat Anda.</p>
                    </div>
                </template>
                <p x-show="!bill.payment && !bill.binance" class="reseller-note">Jangan membayar ulang. Hubungi admin dengan referensi tagihan ini bila kode belum tersedia.</p>
                <p x-show="bill.kind === 'store'" class="fund-caption">Tunjukkan kode ini kepada kasir. Biaya kasir <span x-text="money(bill.summary?.cashier)"></span> sudah termasuk.</p>
                <p x-show="!bill.binance" class="fund-caption" x-text="bill.kind === 'store' ? 'Total tunai di kasir' : 'Total bayar'"></p>
                <strong x-show="!bill.binance" class="fund-figure" x-text="money(bill.summary?.cash_total ?? bill.summary?.total)"></strong>
                <p x-show="!bill.binance" class="fund-caption">Saldo masuk <strong x-text="money(bill.summary?.credit)"></strong></p>
                <p class="fund-caption" x-show="bill.summary?.unique">Bayar tepat sampai tiga digit terakhir.</p>
                <div class="fund-count" x-show="remaining > 0">
                    <x-sks-icon name="clock" size="16" />Sisa waktu <time :datetime="'PT' + remaining + 'S'" x-text="timerText"></time>
                </div>
                <p x-show="!remaining" role="alert">Waktu habis. Jangan melanjutkan pembayaran.</p>
                <div role="status" x-show="!bill.binance || message" class="fund-signal">
                    <span class="fund-indicator" :class="{ 'fund-offline': message }" aria-hidden="true"></span>
                    <span x-text="message || (checking ? 'Memeriksa pembayaran…' : last ? 'Belum terverifikasi · ' + last : 'Menunggu pembayaran…')"></span>
                </div>
                <button type="button" x-show="!bill.binance && remaining && bill.payment" class="sks-primary w-full" @click="check()" :disabled="checking || halted"
                        x-text="checking ? 'Memeriksa…' : 'Saya sudah bayar'">Saya sudah bayar</button>
                <p class="fund-caption mt-2" x-show="!bill.binance">Status diperbarui otomatis. Jangan membayar dua kali.</p>
            </div>
        </template>
        <template x-if="bill?.state === 'submitted'">
            <div class="fund-confirmed" role="status"
                 x-data="depositTracker(@js(route('deposits.status')), [bill.id], true, [bill.id])"
                 @visibilitychange.document="document.hidden ? pause() : check()" @online.window="check()"
                 @pagehide.window="pause()" @pageshow.window="if ($event.persisted) check()">
                <span class="fund-emblem"><x-sks-icon name="clock" size="34" /></span>
                <p class="fund-caption">Saldo yang akan masuk</p>
                <strong class="fund-figure" x-text="money(bill.summary?.credit)"></strong>
                <p class="text-sm">Bukti Binance Pay sudah diterima. Anda dapat menutup jendela ini dan memantau hasilnya di riwayat deposit.</p>
                <p class="fund-caption">Jangan membayar ulang. Status diperbarui otomatis.</p>
                <p x-show="message" x-text="message" class="fund-caption"></p>
                <button type="button" class="sks-primary w-full" @click="$root.closest('dialog').close()">Mengerti</button>
                <a class="fund-save" :href="bill?.details">Lihat rincian</a>
            </div>
        </template>
        <template x-if="bill?.state === 'paid'">
            <div class="fund-confirmed" role="status">
                <span class="fund-emblem"><x-sks-icon name="check" size="36" /></span>
                <p class="fund-caption">Saldo ditambahkan</p>
                <strong class="fund-figure" x-text="'+' + money(bill.summary?.credit)"></strong>
                <p>Saldo saat ini <strong x-text="money(bill.balance)"></strong></p>
                <p class="fund-caption">Halaman akan dimuat ulang otomatis.</p>
                <button x-ref="done" type="button" class="sks-primary w-full" @click="$root.close()">Selesai</button>
            </div>
        </template>
        <p x-show="bill && !['unpaid','submitted','paid'].includes(bill.state)" class="reseller-note">
            Jangan membayar ulang. Jika dana sudah terpotong, hubungi admin dengan referensi tagihan ini.
        </p>
        <a x-show="bill && !['unpaid','submitted','paid'].includes(bill.state)" :href="bill?.details" class="fund-save">Lihat rincian</a>
        <a x-show="error" href="{{ route('deposits.history') }}" class="fund-save">Buka riwayat deposit</a>
    </div>
</dialog>
