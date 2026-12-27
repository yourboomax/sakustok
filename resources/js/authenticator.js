// Halaman terpisah tanpa Alpine, pelacak, penyimpanan atau permintaan jaringan.
import { Secret, TOTP } from 'otpauth';

const element = name => document.getElementById('local-' + name);
const input = element('secret');
const output = element('code');
const copy = element('copy');
const error = element('error');
const time = element('time');
const message = element('message');
const progress = element('progress');
const generate = element('generate');
const initial = message.textContent;
let current = null;
let expires = 0;
let timer;
let lastStep;

function clear(reason = initial) {
    window.clearInterval(timer);
    current?.secret.bytes.fill(0);
    current = null;
    lastStep = undefined;
    expires = 0;
    input.value = '';
    copy.disabled = true;
    output.textContent = '••• •••';
    time.textContent = 'Menunggu kunci';
    progress.value = 0;
    message.textContent = reason;
    error.hidden = true;
}

function update() {
    if (!expires || Date.now() >= expires) {
        clear('Waktu habis. Kunci dan kode sudah dibersihkan.');
        return;
    }
    if (!current) return;
    const now = Date.now();
    const step = Math.floor(now / 30000);
    if (step !== lastStep) {
        output.textContent = current.generate({timestamp: now});
        copy.disabled = false;
        lastStep = step;
        message.textContent = initial;
    }
    const seconds = 30 - Math.floor(now / 1000) % 30;
    if (progress.value !== seconds) {
        time.textContent = 'Berlaku ' + seconds + ' detik lagi';
        progress.value = seconds;
    }
}

function begin() {
    const key = input.value.toUpperCase().replace(/\s/g, '').replace(/=+$/, '');
    clear();
    try {
        if (key.length < 16 || key.length > 128 || !/^[A-Z2-7]+$/.test(key)) throw new Error();
        const secret = Secret.fromBase32(key);
        if (secret.base32.replace(/=+$/, '') !== key) throw new Error();
        current = new TOTP({secret, digits: 6, period: 30, algorithm: 'SHA1'});
        expires = Date.now() + 120000;
        update();
        timer = window.setInterval(update, 250);
    } catch {
        clear();
        error.textContent = 'Periksa kunci Base32 dari akun Anda. Gunakan 16–128 karakter A–Z dan 2–7.';
        error.hidden = false;
        input.focus();
    }
}

input.addEventListener('input', () => {
    const typing = input.value;
    clear();
    input.value = typing;
    if (typing) {
        expires = Date.now() + 120000;
        timer = window.setInterval(update, 500);
    }
});
input.addEventListener('keydown', event => {
    if (event.key === 'Enter') begin();
});
generate.addEventListener('click', begin);
element('clear').addEventListener('click', () => {
    clear('Kunci dan kode sudah dibersihkan.');
    input.focus();
});
copy.addEventListener('click', async () => {
    update();
    if (!current) return;
    const step = lastStep;
    try {
        await navigator.clipboard.writeText(output.textContent);
        if (step === lastStep) message.textContent = 'Kode tersalin. Jangan membagikannya kepada orang lain.';
    } catch {
        if (step === lastStep) message.textContent = 'Pilih dan salin kode secara manual.';
    }
});
window.addEventListener('pagehide', () => clear());
window.addEventListener('pageshow', () => clear());
document.addEventListener('visibilitychange', () => {
    if (!document.hidden && expires) update();
});
input.disabled = false;
generate.disabled = false;
clear();
