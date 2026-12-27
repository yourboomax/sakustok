#!/usr/bin/env bash
# Pasang satu rilis SakuStok di ~/sakustok. Dijalankan release-command.sh setelah CI hijau.
# Omnisaku dan SakuPlay tidak disentuh.
set -Eeuo pipefail

SHA="${1:?pakai: remote-release.sh <commit-sha>}"
APP="$HOME/sakustok"
RELEASE="$HOME/deploy-releases-sakustok/$SHA.tar"
PHP_BIN="/usr/local/bin/php"
COMPOSER_BIN="/usr/local/bin/composer"

say() { printf '%s\n' "$*"; }
fail() { printf 'GAGAL: %s\n' "$*" >&2; exit 1; }

[ -f "$RELEASE" ] || fail "Arsip rilis tidak ditemukan"
case "$APP" in "$HOME/sakustok") ;; *) fail "Target tidak valid" ;; esac
[ -s "$APP/.env" ] || fail ".env tidak ditemukan; ini bukan instalasi yang sudah berjalan"
cd "$APP"

[ -f storage/app/deployed-sha.txt ] || fail "Berkas storage/app/deployed-sha.txt tidak ditemukan"
read -r CURRENT < storage/app/deployed-sha.txt
say "Versi saat ini: ${CURRENT:0:7}"
if [ "$CURRENT" = "$SHA" ]; then
    say "Rilis ${SHA:0:7} sudah terpasang. Tidak ada perubahan."
    exit 0
fi
NEWEST="$(ls -t "$HOME/sakustok-backups"/*.sql 2>/dev/null | head -1)"
[ -n "$NEWEST" ] || fail "Backup pra-rilis tidak ditemukan"
if ps -C php -u "$USER" -o args= | grep -Eq 'artisan (queue:work|horizon|octane)( |$)'; then fail "Masih ada worker aktif; hentikan dulu."; fi

# Kunci yang sama dengan cron hosting agar tidak ada dua proses migrasi/cache bersamaan.
lock_fd=""
exec {lock_fd}>storage/framework/schedule-run.lock
waited=0
until /usr/bin/flock -n "$lock_fd"; do
    waited=$((waited + 1))
    [ "$waited" -le 60 ] || fail "Kunci scheduler tidak diperoleh dalam 60 detik. Tidak ada perubahan."
    sleep 1
done
trap 'flock -u "$lock_fd" 2>/dev/null || true' EXIT

# Lewat tabel, bukan model: kode baru yang belum dimigrasi dapat merujuk kolom yang belum ada, sehingga
# rilis yang berhenti di tengah tidak bisa diulang.
count_products() {
    "$PHP_BIN" -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo $a["db"]->table("products")->count();'
}
PRODUCTS_BEFORE="$(count_products)"
say "Produk sebelum rilis: $PRODUCTS_BEFORE"

# 1. Kode dan dependensi. Arsip berisi public/build sehingga manifest dan aset baru tiba bersama.
tar -xf "$RELEASE" -C "$APP"
[ -f public/build/manifest.json ] && [ ! -L public/build/manifest.json ] && [ -s public/build/manifest.json ] \
    || fail "Manifest Vite (public/build/manifest.json) hilang, berupa symlink, atau kosong setelah ekstraksi arsip"
# Jangan lewat shebang: pada PATH penerima, php adalah SAPI web dan Composer berhenti setelah kode tersalin.
"$PHP_BIN" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet
say "Kode dan dependensi terpasang"

# 2. Migrasi. Semua migrasi wajib lolos review sebelum masuk main; skrip ini tidak menilai isinya.
"$PHP_BIN" artisan migrate --force --no-interaction

# 3. Segarkan cache. Urutan ini menjaga permintaan tetap dilayani tanpa cache di antara langkah.
"$PHP_BIN" artisan optimize:clear >/dev/null
"$PHP_BIN" artisan config:cache >/dev/null
"$PHP_BIN" artisan route:cache >/dev/null
"$PHP_BIN" artisan view:cache >/dev/null
# Cache konfigurasi memuat rahasia .env; artefak dari arsip bisa berizin 644.
chmod 600 bootstrap/cache/config.php bootstrap/cache/routes-v7.php 2>/dev/null || true
say "Cache konfigurasi, rute, dan view diperbarui"

# 4. Verifikasi aplikasi dan pengaman dasar.
"$PHP_BIN" -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$problems = [];
$db = app("db")->connection();
if ($db->getDatabaseName() !== "omnisaku_sakustok") $problems[] = "database";
if (! $app->configurationIsCached()) $problems[] = "config tidak ter-cache";
if (! $app->routesAreCached()) $problems[] = "rute tidak ter-cache";
if (config("app.debug") !== false) $problems[] = "debug aktif";
if (config("app.url") !== "https://sakustok.id") $problems[] = "APP_URL";
if (config("session.secure") !== true) $problems[] = "cookie tidak secure";
if (app("router")->getRoutes()->getByName("login") === null) $problems[] = "rute login hilang";
$private = app("router")->getRoutes()->getByName("private.create");
if ($private === null || ! str_ends_with($private->uri(), "{entry}")) $problems[] = "rute privat hilang";
if (! preg_match("/\\A[a-f0-9]{64}\\z/", App\Services\AdminEntry::segment())) $problems[] = "segmen admin tidak valid";
if ($problems) { fwrite(STDERR, "Pemeriksaan rilis: ".implode(", ", $problems)."\n"); exit(3); }
echo "Pemeriksaan aplikasi: OK\n";
echo "Transaksi aktif: ", App\Services\TradingMode::ordersEnabled() ? "ya" : "tidak", "; deposit aktif: ", App\Services\TradingMode::depositsEnabled() ? "ya" : "tidak", PHP_EOL;
'

PRODUCTS_AFTER="$(count_products)"
[ "$PRODUCTS_AFTER" = "$PRODUCTS_BEFORE" ] || fail "Jumlah produk berubah ($PRODUCTS_BEFORE -> $PRODUCTS_AFTER). Periksa sebelum menyatakan rilis selesai."

echo "$SHA" > storage/app/deployed-sha.txt
say "Rilis ${SHA:0:7} terpasang dan diverifikasi"
