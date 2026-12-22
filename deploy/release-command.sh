#!/usr/bin/env bash
# Kunci SSH GitHub Actions memakai forced command ini, bukan shell.
# Workflow mengirim base64 dari paket luar yang berisi SHA.tar dan SHA256SUMS.
set -Eeuo pipefail

export PATH="/usr/bin:/bin"
export LC_ALL=C

HOME_DIR="$HOME"
APP="$HOME_DIR/sakustok"
RELEASES="$HOME_DIR/deploy-releases-sakustok"
PHP_BIN="${PHP_BIN:-/usr/local/bin/php}"

fail() { printf 'Ditolak: %s\n' "$*" >&2; exit 1; }
[ "$#" -eq 0 ] || fail "Argumen tidak diizinkan"
[ -z "${SSH_ORIGINAL_COMMAND:-}" ] || fail "Kunci ini hanya menerima paket rilis SakuStok"
case "$APP" in "$HOME_DIR/sakustok") ;; *) fail "Target tidak valid" ;; esac
[ -s "$APP/.env" ] || fail "Instalasi aktif tidak ditemukan"
[ -f "$APP/deploy/validate-archive.sh" ] && [ ! -L "$APP/deploy/validate-archive.sh" ] || fail "Validator arsip tidak ditemukan"

install -d -m 700 "$HOME_DIR/.sakustok" "$RELEASES"
tmp_target=""
WORK="$(mktemp -d "$HOME_DIR/.sakustok/deploy-in.XXXXXX")"
trap 'rm -rf "$WORK" ${tmp_target:+"$tmp_target"}' EXIT

/usr/bin/base64 -d > "$WORK/package.tar" || fail "Paket base64 tidak valid"
[ "$(/usr/bin/stat -c %s "$WORK/package.tar")" -le 104857600 ] || fail "Paket lebih besar dari batas 100 MB"

# Validasi envelope, checksum, tipe berkas, dan seluruh path secara fail-closed.
sha="$(/usr/bin/bash "$APP/deploy/validate-archive.sh" "$WORK/package.tar" "$WORK")"
[ "${#sha}" -eq 40 ] || fail "SHA hasil validasi tidak valid"
case "$sha" in *[!0-9a-f]*) fail "SHA hasil validasi tidak valid" ;; esac
archive="$WORK/envelope/$sha.tar"
[ -f "$archive" ] && [ ! -L "$archive" ] || fail "Arsip hasil validasi tidak ditemukan"

# Kunci terpisah untuk mencegah race condition antar dua sesi SSH deploy paralel
# (tidak menggantikan atau melemahkan flock schedule-run.lock di remote-release.sh).
deploy_lock_fd=""
exec {deploy_lock_fd}>"$HOME_DIR/.sakustok/release-command.lock"
/usr/bin/flock -w 30 "$deploy_lock_fd" || fail "Proses deploy lain sedang berjalan; coba lagi nanti"

# Hanya pindahkan berkas rilis ke direktori SakuStok, lalu biarkan skrip instalasi lokal bekerja.
TARGET="$RELEASES/$sha.tar"
if [ -f "$TARGET" ]; then
    old_sum="$(/usr/bin/sha256sum "$TARGET" | cut -d' ' -f1)"
    new_sum="$(/usr/bin/sha256sum "$archive" | cut -d' ' -f1)"
    if [ "$old_sum" != "$new_sum" ]; then
        printf 'Arsip tersimpan: %s\nArsip dikirim : %s\n' "$old_sum" "$new_sum" >&2
        fail "SHA yang sama sudah memiliki arsip berbeda: paket untuk satu SHA harus identik byte demi byte. Bangun ulang dengan deploy/build-release.sh; jangan menghapus arsip lama tanpa memeriksa rilis yang memakainya."
    fi
else
    tmp_target="$(mktemp "$RELEASES/.${sha}.tmp.XXXXXX")"
    install -m 600 "$archive" "$tmp_target"
    mv "$tmp_target" "$TARGET"
fi
printf 'Paket rilis terverifikasi: %s (%s byte).\n' "$sha" "$(/usr/bin/stat -c %s "$TARGET")"

# Deploy dibatasi ke aplikasi SakuStok; skrip memeriksa migrasi dan keadaan aplikasi.
# Tutup FD lock di subshell proses anak agar tidak diwariskan, sementara proses induk
# tetap memegang flock hingga keduanya selesai.
(eval "exec ${deploy_lock_fd}>&-"; exec "$PHP_BIN" "$APP/deploy/backup-database.php")
(eval "exec ${deploy_lock_fd}>&-"; exec /usr/bin/bash "$APP/deploy/remote-release.sh" "$sha")
