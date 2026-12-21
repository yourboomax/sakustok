#!/usr/bin/env bash
# Kunci SSH GitHub Actions memakai forced command ini, bukan shell.
# Workflow mengirim base64 dari paket luar yang berisi SHA.tar dan SHA256SUMS.
set -Eeuo pipefail

export PATH="/usr/bin:/bin"

HOME_DIR="$HOME"
APP="$HOME_DIR/sakustok"
RELEASES="$HOME_DIR/deploy-releases-sakustok"

fail() { printf 'Ditolak: %s\n' "$*" >&2; exit 1; }
[ "$#" -eq 0 ] || fail "Argumen tidak diizinkan"
[ -z "${SSH_ORIGINAL_COMMAND:-}" ] || fail "Kunci ini hanya menerima paket rilis SakuStok"
case "$APP" in "$HOME_DIR/sakustok") ;; *) fail "Target tidak valid" ;; esac
[ -s "$APP/.env" ] || fail "Instalasi aktif tidak ditemukan"
[ -f "$APP/deploy/validate-archive.sh" ] || fail "Validator arsip tidak ditemukan"

install -d -m 700 "$HOME_DIR/.sakustok" "$RELEASES"
WORK="$(mktemp -d "$HOME_DIR/.sakustok/deploy-in.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

/usr/bin/base64 -d > "$WORK/package.tar" || fail "Paket base64 tidak valid"
[ "$(stat -c %s "$WORK/package.tar")" -le 104857600 ] || fail "Paket lebih besar dari batas 100 MB"

# Validasi envelope, checksum, tipe berkas, dan seluruh path secara fail-closed.
sha="$(/usr/bin/bash "$APP/deploy/validate-archive.sh" "$WORK/package.tar" "$WORK")"
archive="$WORK/envelope/$sha.tar"

# Hanya pindahkan berkas rilis ke direktori SakuStok, lalu biarkan skrip instalasi lokal bekerja.
TARGET="$RELEASES/$sha.tar"
if [ -f "$TARGET" ]; then
    [ "$(/usr/bin/sha256sum "$TARGET" | cut -d' ' -f1)" = "$(/usr/bin/sha256sum "$archive" | cut -d' ' -f1)" ] || fail "SHA yang sama sudah memiliki arsip berbeda"
else
    install -m 600 "$archive" "$TARGET"
fi
printf 'Paket rilis terverifikasi: %s (%s byte).\n' "$sha" "$(stat -c %s "$TARGET")"

# Deploy dibatasi ke aplikasi SakuStok; skrip memeriksa migrasi dan keadaan aplikasi.
/usr/local/bin/php "$APP/deploy/backup-database.php"
/usr/bin/bash "$APP/deploy/remote-release.sh" "$sha"
