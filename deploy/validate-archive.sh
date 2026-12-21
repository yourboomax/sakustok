#!/usr/bin/env bash
# Validasi ketat dan fail-closed untuk paket rilis (release.tar berisi SHA.tar + SHA256SUMS).
# Pemakaian: validate-archive.sh <package.tar> <work-dir>
# Pada sukses: mengekstrak envelope ke <work-dir>/envelope dan mencetak SHA 40-hex ke stdout.
set -Eeuo pipefail

export LC_ALL=C

PACKAGE="${1:?pakai: validate-archive.sh <package.tar> <work-dir>}"
WORK="${2:?pakai: validate-archive.sh <package.tar> <work-dir>}"
MAX_BYTES=104857600

TAR_BIN="/usr/bin/tar"
AWK_BIN="/usr/bin/awk"
GREP_BIN="/usr/bin/grep"
SHA256_BIN="/usr/bin/sha256sum"
STAT_BIN="/usr/bin/stat"
WC_BIN="/usr/bin/wc"
TR_BIN="/usr/bin/tr"
[ -x "$TAR_BIN" ] || TAR_BIN="$(command -v tar)"
[ -x "$AWK_BIN" ] || AWK_BIN="$(command -v awk)"
[ -x "$GREP_BIN" ] || GREP_BIN="$(command -v grep)"
[ -x "$SHA256_BIN" ] || SHA256_BIN="$(command -v sha256sum)"
[ -x "$STAT_BIN" ] || STAT_BIN="$(command -v stat)"
[ -x "$WC_BIN" ] || WC_BIN="$(command -v wc)"
[ -x "$TR_BIN" ] || TR_BIN="$(command -v tr)"

fail() { printf 'Ditolak: %s\n' "$*" >&2; exit 1; }

[ -f "$PACKAGE" ] && [ ! -L "$PACKAGE" ] || fail "Paket tidak ditemukan atau berupa symlink"
pkg_size="$("$STAT_BIN" -c %s "$PACKAGE")"
case "$pkg_size" in ''|*[!0-9]*) fail "Ukuran paket tidak valid" ;; esac
[ "$pkg_size" -gt 0 ] || fail "Paket kosong"
[ "$pkg_size" -le "$MAX_BYTES" ] || fail "Paket lebih besar dari batas 100 MB"

mkdir -p "$WORK"
[ -d "$WORK" ] && [ ! -L "$WORK" ] || fail "Direktori kerja tidak valid"
ENV_DIR="$WORK/envelope"
rm -rf "$ENV_DIR"
case "$(uname -s 2>/dev/null || true)" in
    MINGW*|MSYS*) (umask 077 && mkdir -p "$ENV_DIR") ;;
    *) install -d -m 700 "$ENV_DIR" ;;
esac

# 1. Validasi envelope package.tar (tanpa /dev/fd agar kompatibel dengan hosting).
"$TAR_BIN" --quoting-style=literal -tf "$PACKAGE" > "$WORK/env_entries.txt" || fail "Paket tar tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tf "$PACKAGE" > "$WORK/env_entries.esc" || fail "Daftar escape paket tar tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tvf "$PACKAGE" > "$WORK/env_verbose.txt" || fail "Metadata paket tar tidak dapat dibaca"

cmp -s "$WORK/env_entries.txt" "$WORK/env_entries.esc" || fail "Paket memuat nama berkas dengan karakter khusus atau baris baru"
env_line_count="$("$WC_BIN" -l < "$WORK/env_entries.txt" | "$TR_BIN" -d ' ')"
env_verb_count="$("$WC_BIN" -l < "$WORK/env_verbose.txt" | "$TR_BIN" -d ' ')"
[ "$env_line_count" -eq "$env_verb_count" ] || fail "Paket memuat nama berkas dengan karakter baris baru"
[ "$env_line_count" -eq 2 ] || fail "Paket harus memuat tepat dua berkas"

if "$AWK_BIN" '$1 !~ /^-[rwxstST-]{9}$/ { found=1 } END { exit !found }' "$WORK/env_verbose.txt"; then
    fail "Paket memuat berkas selain berkas biasa"
fi

has_sums=0
archive_name=""
while IFS= read -r entry; do
    case "$entry" in
        SHA256SUMS)
            [ "$has_sums" -eq 0 ] || fail "Entri SHA256SUMS ganda"
            has_sums=1
            ;;
        [0-9a-f][0-9a-f]*.tar)
            [ -z "$archive_name" ] || fail "Entri arsip rilis ganda"
            archive_name="$entry"
            ;;
        *) fail "Nama berkas paket tidak diizinkan" ;;
    esac
done < "$WORK/env_entries.txt"

[ "$has_sums" -eq 1 ] && [ -n "$archive_name" ] || fail "Arsip rilis atau SHA256SUMS tidak ditemukan"
sha="${archive_name%.tar}"
[ "${#sha}" -eq 40 ] || fail "Panjang SHA tidak valid"
case "$sha" in *[!0-9a-f]*) fail "SHA tidak valid" ;; esac

"$TAR_BIN" -xf "$PACKAGE" -C "$ENV_DIR"
[ -f "$ENV_DIR/SHA256SUMS" ] && [ ! -L "$ENV_DIR/SHA256SUMS" ] || fail "SHA256SUMS hasil ekstrak tidak valid"
[ -f "$ENV_DIR/$archive_name" ] && [ ! -L "$ENV_DIR/$archive_name" ] || fail "Arsip rilis hasil ekstrak tidak valid"

[ "$("$WC_BIN" -l < "$ENV_DIR/SHA256SUMS" | "$TR_BIN" -d ' ')" -eq 1 ] || fail "Checksum harus tepat satu baris"
"$GREP_BIN" -Eq "^[0-9a-f]{64}  ${sha}\\.tar$" "$ENV_DIR/SHA256SUMS" || fail "Checksum menyebut berkas yang salah"
(cd "$ENV_DIR" && "$SHA256_BIN" -c --quiet SHA256SUMS) || fail "Checksum paket tidak cocok"

# 2. Validasi metadata dan seluruh path di dalam arsip rilis SHA.tar secara eksplisit & fail-closed.
archive="$ENV_DIR/$archive_name"
"$TAR_BIN" --quoting-style=literal -tf "$archive" > "$WORK/paths.txt" || fail "Arsip rilis tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tf "$archive" > "$WORK/paths.esc" || fail "Daftar escape arsip rilis tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tvf "$archive" > "$WORK/paths_verbose.txt" || fail "Metadata arsip rilis tidak dapat dibaca"

line_count="$("$WC_BIN" -l < "$WORK/paths.txt" | "$TR_BIN" -d ' ')"
esc_count="$("$WC_BIN" -l < "$WORK/paths.esc" | "$TR_BIN" -d ' ')"
verb_count="$("$WC_BIN" -l < "$WORK/paths_verbose.txt" | "$TR_BIN" -d ' ')"
[ "$esc_count" -gt 0 ] || fail "Arsip rilis kosong"
cmp -s "$WORK/paths.txt" "$WORK/paths.esc" || fail "Arsip rilis memuat nama berkas dengan karakter khusus atau baris baru"
[ "$line_count" -eq "$esc_count" ] && [ "$line_count" -eq "$verb_count" ] || fail "Arsip rilis memuat nama berkas dengan karakter baris baru"

# Hanya izinkan berkas biasa (-) dan direktori (d); blokir symlink (l), hardlink (h), FIFO (p), device (b/c), socket (s).
if "$AWK_BIN" '$1 !~ /^[-d][rwxstST-]{9}$/ { found=1 } END { exit !found }' "$WORK/paths_verbose.txt"; then
    fail "Arsip memuat symlink, hardlink, atau tipe berkas khusus"
fi

# Periksa setiap path secara independen dengan awk (cepat, deterministik, bebas false-positive).
"$AWK_BIN" '
function reject(reason, path) {
    printf "Ditolak: %s (%s)\n", reason, path > "/dev/stderr"
    bad = 1
    exit 1
}
BEGIN { bad = 0 }
{
    raw = $0
    if (raw == "") reject("Arsip memuat path kosong", raw)
    # Tolak karakter kontrol (0x01-0x1F, 0x7F) termasuk CR dan backslash.
    if (raw ~ /[\001-\037\177\\]/) reject("Arsip memuat karakter tidak aman", raw)
    if (raw ~ /^\//) reject("Arsip memuat absolute path", raw)
    if (raw ~ /^\.\// || raw == ".") reject("Arsip memuat path awalan ./", raw)
    if (raw ~ /\/\//) reject("Arsip memuat pemisah ganda", raw)
    if (("/" raw "/") ~ /\/\.\.\//) reject("Arsip memuat komponen path ..", raw)

    # Normalisasi trailing slash khusus direktori.
    is_dir = (raw ~ /\/$/)
    p = raw
    sub(/\/$/, "", p)
    if (p == "") reject("Arsip memuat path kosong", raw)

    # Nama berkas (basename) & versi huruf kecil untuk aturan case-insensitive.
    base = p
    sub(/^.*\//, "", base)
    lbase = tolower(base)

    # Izinkan eksplisit hanya berkas biasa placeholder repositori valid (bukan direktori).
    if (! is_dir && p == ".env.example") next
    if (p == "bootstrap/cache") next
    if (! is_dir && (p == "bootstrap/cache/.gitignore" || p == "bootstrap/cache/.gitkeep")) next
    if (p ~ /^storage(\/app(\/(private|public))?|\/framework(\/(cache(\/data)?|sessions|testing|views))?|\/logs)?$/) next
    if (! is_dir && p ~ /^storage(\/app(\/(private|public))?|\/framework(\/(cache(\/data)?|sessions|testing|views))?|\/logs)\/\.(gitignore|gitkeep)$/) next

    # Tolak seluruh isi lain di bootstrap/cache dan storage.
    if (p ~ /^bootstrap\/cache\//) reject("Arsip memuat cache runtime", raw)
    if (p ~ /^storage\//) reject("Arsip memuat data runtime storage", raw)

    # Tolak file .env beserta variannya (kecuali root .env.example yang sudah diizinkan di atas).
    if (lbase ~ /^\.env/ || lbase ~ /\.env$/) reject("Arsip memuat berkas environment", raw)

    # Tolak VCS, dependensi runtime, backup, dan symlink/build runtime.
    if (p ~ /(^|\/)\.git(\/|$)/) reject("Arsip memuat metadata git", raw)
    if (p ~ /^vendor(\/|$)/) reject("Arsip memuat direktori vendor", raw)
    if (p ~ /(^|\/)node_modules(\/|$)/) reject("Arsip memuat node_modules", raw)
    if (p ~ /^sakustok-backups(\/|$)/) reject("Arsip memuat direktori backup", raw)
    if (p == "public/hot" || p ~ /^public\/storage(\/|$)/) reject("Arsip memuat artefak runtime publik", raw)

    # Tolak kunci privat, sertifikat, kredensial, dump database, dan log.
    if (lbase ~ /\.(pem|key|p12|pfx|jks|keystore|ppk|kdbx)$/) reject("Arsip memuat kunci privat atau sertifikat", raw)
    if (lbase ~ /^(id_rsa|id_ed25519|id_ecdsa|id_dsa)(\..*)?$/) reject("Arsip memuat kunci SSH", raw)
    if (lbase ~ /^(auth\.json|credentials\.json|service-account.*\.json|\.netrc|\.htpasswd|\.npmrc)$/) reject("Arsip memuat berkas kredensial", raw)
    if (lbase ~ /\.(sql|sql\.gz|sql\.bz2|sql\.xz|dump|bak|sqlite|sqlite3|db)$/) reject("Arsip memuat dump atau basis data", raw)
    if (lbase ~ /\.(log|tmp)$/) reject("Arsip memuat berkas log atau sementara", raw)
}
END { if (bad) exit 1 }
' "$WORK/paths.txt"

# Tipe non-direktori/non-berkas-biasa sudah ditolak pada pemeriksaan mode tar -tvf di atas.
printf '%s\n' "$sha"
