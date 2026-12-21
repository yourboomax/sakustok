#!/usr/bin/env bash
# Kunci SSH GitHub Actions memakai forced command ini, bukan shell.
# Workflow mengirim base64 dari paket luar yang berisi SHA.tar dan SHA256SUMS.
set -Eeuo pipefail

HOME_DIR="$HOME"
APP="$HOME_DIR/sakustok"
RELEASES="$HOME_DIR/deploy-releases-sakustok"
PHP_BIN="${PHP_BIN:-/usr/local/bin/php}"

fail() { printf 'Ditolak: %s\n' "$*" >&2; exit 1; }
[ -z "${SSH_ORIGINAL_COMMAND:-}" ] || fail "Kunci ini hanya menerima paket rilis SakuStok"
case "$APP" in "$HOME_DIR/sakustok") ;; *) fail "Target tidak valid" ;; esac
[ -s "$APP/.env" ] || fail "Instalasi aktif tidak ditemukan"

install -d -m 700 "$HOME_DIR/.sakustok" "$RELEASES"
WORK="$(mktemp -d "$HOME_DIR/.sakustok/deploy-in.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

/usr/bin/base64 -d > "$WORK/package.tar" || fail "Paket base64 tidak valid"
[ "$(stat -c %s "$WORK/package.tar")" -le 104857600 ] || fail "Paket lebih besar dari batas 100 MB"

# Validasi nama dan jenis entri sebelum diekstrak.
# Hosting ini menonaktifkan /dev/fd (process substitution gagal), jadi tar dibaca dari berkas sementara.
/usr/bin/tar -tf "$WORK/package.tar" > "$WORK/entries.txt"
entries=()
while IFS= read -r entry; do entries+=("$entry"); done < "$WORK/entries.txt"
[ "${#entries[@]}" -eq 2 ] || fail "Paket harus memuat tepat dua berkas"
archive_name=""
for entry in "${entries[@]}"; do
    case "$entry" in
        SHA256SUMS) ;;
        [0-9a-f][0-9a-f]*.tar) archive_name="$entry" ;;
        *) fail "Nama berkas paket tidak diizinkan" ;;
    esac
done
[ -n "$archive_name" ] || fail "Arsip rilis tidak ditemukan"
if /usr/bin/tar -tvf "$WORK/package.tar" | /usr/bin/awk '$1 !~ /^-/ { found=1 } END { exit !found }'; then
    fail "Paket memuat berkas selain berkas biasa"
fi
/usr/bin/tar -xf "$WORK/package.tar" -C "$WORK"
sha="${archive_name%.tar}"
[ "${#sha}" -eq 40 ] || fail "Panjang SHA tidak valid"
case "$sha" in *[!0-9a-f]*) fail "SHA tidak valid" ;; esac
[ "$(wc -l < "$WORK/SHA256SUMS" | tr -d ' ')" -eq 1 ] || fail "Checksum harus tepat satu baris"
/usr/bin/grep -Eq "^[0-9a-f]{64}  ${sha}\\.tar$" "$WORK/SHA256SUMS" || fail "Checksum menyebut berkas yang salah"
(cd "$WORK" && /usr/bin/sha256sum -c --quiet SHA256SUMS) || fail "Checksum paket tidak cocok"

archive="$WORK/$archive_name"
/usr/bin/tar -tf "$archive" > "$WORK/paths.txt"
paths=()
while IFS= read -r path; do paths+=("$path"); done < "$WORK/paths.txt"
[ "${#paths[@]}" -gt 0 ] || fail "Arsip rilis kosong"
for path in "${paths[@]}"; do
    case "$path" in /*|../*|*/../*|*/..) fail "Arsip memuat path tidak aman" ;; esac
done
if /usr/bin/tar -tvf "$archive" | /usr/bin/awk '$1 !~ /^[-d]/{ found=1 } END { exit !found }'; then
    fail "Arsip memuat symlink atau tipe berkas khusus"
fi
# Penyaringan dua tahap karena grep POSIX tidak mendukung lookahead: tahap 1 memilih
# path sensitif, tahap 2 membuang yang memang diizinkan.
# Tanpa -q: grep -q berhenti pada kecocokan pertama, produsennya kena SIGPIPE, dan
# dengan pipefail pipeline dianggap gagal sehingga pemeriksaan ini terlewat diam-diam.
# Yang diizinkan: .env.example (template tanpa rahasia), entri direktori (berakhir /),
# dan placeholder .gitignore/.gitkeep. Berkas runtime atau rahasia lain ditolak.
if printf '%s\n' "${paths[@]}" | /usr/bin/grep -E '(^|/)(\.env|\.env\.[^/]+)$|^bootstrap/cache/[^/]+$|^storage/' > "$WORK/sensitive.txt"; then
    if /usr/bin/grep -Ev '(^|/)\.env\.example$|/$|(^|/)(\.gitignore|\.gitkeep)$' "$WORK/sensitive.txt" >/dev/null; then
        fail "Arsip memuat rahasia atau data runtime"
    fi
fi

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
    install -m 600 "$archive" "$TARGET"
fi
printf 'Paket rilis terverifikasi: %s (%s byte).\n' "$sha" "$(stat -c %s "$TARGET")"

# Deploy dibatasi ke aplikasi SakuStok; skrip memeriksa migrasi dan keadaan aplikasi.
"$PHP_BIN" "$APP/deploy/backup-database.php"
/usr/bin/bash "$APP/deploy/remote-release.sh" "$sha"
