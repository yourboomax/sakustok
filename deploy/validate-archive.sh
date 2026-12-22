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

# Pemeriksa struktur blok TAR 512-byte untuk memastikan tidak ada data/arsip
# tersembunyi setelah blok EOF nol pertama (PHP atau Python; fail-closed bila keduanya tidak ada).
SCAN_PHP=""
if [ -x /usr/local/bin/php ]; then
    SCAN_PHP="/usr/local/bin/php"
elif command -v php >/dev/null 2>&1; then
    SCAN_PHP="$(command -v php)"
fi
SCAN_PY=""
if [ -z "$SCAN_PHP" ]; then
    for cand in python3 python; do
        if command -v "$cand" >/dev/null 2>&1 && "$cand" -c "import sys" >/dev/null 2>&1; then
            SCAN_PY="$cand"
            break
        fi
    done
fi
[ -n "$SCAN_PHP" ] || [ -n "$SCAN_PY" ] || fail "Pemeriksa struktur blok TAR (php/python3) tidak tersedia"

verify_tar_structure() {
    local tar_path="$1"
    local label="$2"
    if [ -n "$SCAN_PHP" ]; then
        "$SCAN_PHP" -r '
            $path = $argv[1];
            $fh = @fopen($path, "rb");
            if (! $fh) { fwrite(STDERR, "tidak dapat membuka berkas\n"); exit(1); }
            $stat = fstat($fh);
            $total = $stat["size"];
            if ($total < 1024 || ($total % 512) !== 0) {
                fwrite(STDERR, "ukuran bukan kelipatan 512 byte\n");
                exit(1);
            }
            $zeroBlock = str_repeat("\0", 512);
            $offset = 0;
            $sawEof = false;
            $eofBlocks = 0;
            while ($offset < $total) {
                $blk = fread($fh, 512);
                if (strlen($blk) !== 512) { fwrite(STDERR, "header tar terpotong\n"); exit(1); }
                if ($sawEof) {
                    if ($blk !== $zeroBlock) {
                        fwrite(STDERR, "ditemukan data tersembunyi setelah blok EOF pada offset $offset\n");
                        exit(1);
                    }
                    $eofBlocks++;
                    $offset += 512;
                    continue;
                }
                if ($blk === $zeroBlock) {
                    $sawEof = true;
                    $eofBlocks = 1;
                    $offset += 512;
                    continue;
                }
                $chksumRaw = trim(substr($blk, 148, 8), "\0 ");
                if ($chksumRaw === "" || ! ctype_digit(str_replace(["8", "9"], "x", $chksumRaw))) {
                    fwrite(STDERR, "checksum header tar tidak valid pada offset $offset\n");
                    exit(1);
                }
                $expected = octdec($chksumRaw);
                $unsigned = 0;
                for ($i = 0; $i < 512; $i++) {
                    $unsigned += ($i >= 148 && $i < 156) ? 32 : ord($blk[$i]);
                }
                if ($unsigned !== $expected) {
                    fwrite(STDERR, "checksum header tar tidak cocok pada offset $offset\n");
                    exit(1);
                }
                $sizeBytes = substr($blk, 124, 12);
                if ((ord($sizeBytes[0]) & 0x80) !== 0) {
                    fwrite(STDERR, "ukuran entri tar base-256 tidak didukung\n");
                    exit(1);
                }
                $sizeRaw = trim($sizeBytes, "\0 ");
                if ($sizeRaw !== "" && ! preg_match("/^[0-7]+$/", $sizeRaw)) {
                    fwrite(STDERR, "ukuran entri tar tidak valid pada offset $offset\n");
                    exit(1);
                }
                $size = $sizeRaw === "" ? 0 : octdec($sizeRaw);
                $dataBlocks = intdiv($size + 511, 512);
                $skip = $dataBlocks * 512;
                if ($offset + 512 + $skip > $total) {
                    fwrite(STDERR, "konten entri tar terpotong pada offset $offset\n");
                    exit(1);
                }
                if ($skip > 0 && fseek($fh, $skip, SEEK_CUR) !== 0) {
                    fwrite(STDERR, "gagal melewati konten entri tar\n");
                    exit(1);
                }
                $offset += 512 + $skip;
            }
            fclose($fh);
            if (! $sawEof || $eofBlocks < 2) {
                fwrite(STDERR, "penanda EOF tar (minimal dua blok nol) tidak lengkap\n");
                exit(1);
            }
        ' "$tar_path" || fail "$label memuat struktur TAR rusak atau data setelah blok EOF"
    else
        "$SCAN_PY" - "$tar_path" <<'PY' || fail "$label memuat struktur TAR rusak atau data setelah blok EOF"
import os, sys

path = sys.argv[1]
total = os.path.getsize(path)
if total < 1024 or total % 512 != 0:
    sys.stderr.write("ukuran bukan kelipatan 512 byte\n")
    sys.exit(1)

zero = b"\0" * 512
saw_eof = False
eof_blocks = 0
offset = 0
with open(path, "rb") as fh:
    while offset < total:
        blk = fh.read(512)
        if len(blk) != 512:
            sys.stderr.write("header tar terpotong\n")
            sys.exit(1)
        if saw_eof:
            if blk != zero:
                sys.stderr.write(f"ditemukan data tersembunyi setelah blok EOF pada offset {offset}\n")
                sys.exit(1)
            eof_blocks += 1
            offset += 512
            continue
        if blk == zero:
            saw_eof = True
            eof_blocks = 1
            offset += 512
            continue
        chk_raw = blk[148:156].strip(b"\0 ")
        if not chk_raw or any(b < 48 or b > 55 for b in chk_raw):
            sys.stderr.write(f"checksum header tar tidak valid pada offset {offset}\n")
            sys.exit(1)
        expected = int(chk_raw, 8)
        actual = sum(32 if 148 <= i < 156 else blk[i] for i in range(512))
        if actual != expected:
            sys.stderr.write(f"checksum header tar tidak cocok pada offset {offset}\n")
            sys.exit(1)
        size_bytes = blk[124:136]
        if size_bytes[0] & 0x80:
            sys.stderr.write("ukuran entri tar base-256 tidak didukung\n")
            sys.exit(1)
        size_raw = size_bytes.strip(b"\0 ")
        if size_raw and any(b < 48 or b > 55 for b in size_raw):
            sys.stderr.write(f"ukuran entri tar tidak valid pada offset {offset}\n")
            sys.exit(1)
        size = int(size_raw, 8) if size_raw else 0
        skip = ((size + 511) // 512) * 512
        if offset + 512 + skip > total:
            sys.stderr.write(f"konten entri tar terpotong pada offset {offset}\n")
            sys.exit(1)
        fh.seek(skip, os.SEEK_CUR)
        offset += 512 + skip

if not saw_eof or eof_blocks < 2:
    sys.stderr.write("penanda EOF tar (minimal dua blok nol) tidak lengkap\n")
    sys.exit(1)
PY
    fi
}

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

# 1. Validasi struktur EOF & envelope package.tar (tanpa /dev/fd agar kompatibel dengan hosting).
verify_tar_structure "$PACKAGE" "Paket"

"$TAR_BIN" --quoting-style=literal -tf "$PACKAGE" > "$WORK/env_entries.txt" || fail "Paket tar tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tf "$PACKAGE" > "$WORK/env_entries.esc" || fail "Daftar escape paket tar tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tvf "$PACKAGE" > "$WORK/env_verbose.txt" || fail "Metadata paket tar tidak dapat dibaca"

cmp -s "$WORK/env_entries.txt" "$WORK/env_entries.esc" || fail "Paket memuat nama berkas dengan karakter khusus atau baris baru"
env_line_count="$("$WC_BIN" -l < "$WORK/env_entries.txt" | "$TR_BIN" -d ' ')"
env_verb_count="$("$WC_BIN" -l < "$WORK/env_verbose.txt" | "$TR_BIN" -d ' ')"
[ "$env_line_count" -eq "$env_verb_count" ] || fail "Paket memuat nama berkas dengan karakter baris baru"
[ "$env_line_count" -eq 2 ] || fail "Paket harus memuat tepat dua berkas"

if "$AWK_BIN" '$1 !~ /^-/ { found=1 } END { exit !found }' "$WORK/env_verbose.txt"; then
    fail "Paket memuat berkas selain berkas biasa"
fi
# Kebijakan izin envelope: hanya regular file non-executable tanpa setuid/setgid/sticky/g+w/o+w.
if "$AWK_BIN" '$1 !~ /^-[r-][w-]-[r-]--[r-]--$/ { found=1 } END { exit !found }' "$WORK/env_verbose.txt"; then
    fail "Paket memuat izin berkas tidak diizinkan (setuid/setgid/sticky/executable/group-write/world-write)"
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

# 2. Validasi struktur EOF, metadata, izin, dan seluruh path di dalam arsip rilis SHA.tar secara fail-closed.
archive="$ENV_DIR/$archive_name"
verify_tar_structure "$archive" "Arsip rilis"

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
if "$AWK_BIN" '$1 !~ /^[-d]/ { found=1 } END { exit !found }' "$WORK/paths_verbose.txt"; then
    fail "Arsip memuat symlink, hardlink, atau tipe berkas khusus"
fi
# Kebijakan izin arsip rilis: tolak setuid (s/S), setgid (s/S), sticky (t/T), group-write, dan world-write.
# Regular file & executable (mis. artisan 0755) serta direktori (0755/0750/0700) tetap diizinkan.
if "$AWK_BIN" '$1 !~ /^[-d][r-][w-][x-][r-]-[x-][r-]-[x-]$/ { found=1 } END { exit !found }' "$WORK/paths_verbose.txt"; then
    fail "Arsip memuat izin berkas tidak diizinkan (setuid/setgid/sticky/group-write/world-write)"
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
    # Tolak karakter kontrol (0x01-0x1F, 0x7F) termasuk CR, LF, dan backslash.
    if (raw ~ /[\001-\037\177\\]/) reject("Arsip memuat karakter tidak aman", raw)
    if (raw ~ /^\//) reject("Arsip memuat absolute path", raw)
    if (raw == "." || raw ~ /^\.\// || ("/" raw) ~ /\/\.\// || raw ~ /\/\.$/) reject("Arsip memuat komponen path .", raw)
    if (raw ~ /\/\//) reject("Arsip memuat pemisah ganda", raw)
    if (("/" raw "/") ~ /\/\.\.\//) reject("Arsip memuat komponen path ..", raw)
    # Tolak segmen nama berkas/direktori berawalan tanda hubung (mencegah option injection).
    if (("/" raw) ~ /\/-/) reject("Arsip memuat nama berkas berawalan tanda hubung", raw)

    # Normalisasi trailing slash khusus direktori.
    is_dir = (raw ~ /\/$/)
    p = raw
    sub(/\/$/, "", p)
    if (p == "") reject("Arsip memuat path kosong", raw)

    # Tolak entri ganda (mencegah penimpaan diam-diam di dalam arsip).
    if (p in seen) reject("Arsip memuat entri ganda", raw)
    seen[p] = 1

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
    # Mencakup: .env, .env_backup, .env.production.bak, prod.env, backup.env, config/prod.env.backup, dll.
    if (lbase ~ /^\.env/ || lbase ~ /\.env($|\.)/) reject("Arsip memuat berkas environment", raw)

    # Tolak VCS, dependensi runtime, backup, dan symlink/build runtime.
    if (p ~ /(^|\/)\.git(\/|$)/) reject("Arsip memuat metadata git", raw)
    if (p ~ /^vendor(\/|$)/) reject("Arsip memuat direktori vendor", raw)
    if (p ~ /(^|\/)node_modules(\/|$)/) reject("Arsip memuat node_modules", raw)
    if (p ~ /^sakustok-backups(\/|$)/) reject("Arsip memuat direktori backup", raw)
    if (p == "public/hot" || p ~ /^public\/storage(\/|$)/) reject("Arsip memuat artefak runtime publik", raw)
    if (p ~ /^public\/build\// && lbase ~ /\.(php|phtml|phar|map)$/) reject("Arsip memuat berkas tidak diizinkan di public/build", raw)

    # Tolak kunci privat, sertifikat, kredensial, authorized_keys, dump database, WAL/SHM, log, dan backup editor.
    if (lbase ~ /\.(pem|key|p12|pfx|jks|keystore|ppk|kdbx)$/) reject("Arsip memuat kunci privat atau sertifikat", raw)
    if (lbase ~ /^(id_rsa|id_ed25519|id_ecdsa|id_dsa)(\..*)?$/) reject("Arsip memuat kunci SSH", raw)
    if (lbase ~ /^(auth\.json|credentials\.json|service-account.*\.json|\.netrc|\.htpasswd|\.npmrc|authorized_keys2?)$/) reject("Arsip memuat berkas kredensial", raw)
    if (lbase ~ /\.(sql|sql\.gz|sql\.bz2|sql\.xz|dump|bak|sqlite|sqlite3|sqlite-wal|sqlite-shm|sqlite3-wal|sqlite3-shm|db|db-wal|db-shm)$/) reject("Arsip memuat dump atau basis data", raw)
    if (lbase ~ /\.(log|tmp)$/) reject("Arsip memuat berkas log atau sementara", raw)
    if (lbase ~ /~$/) reject("Arsip memuat berkas cadangan editor", raw)
}
END { if (bad) exit 1 }
' "$WORK/paths.txt"

printf '%s\n' "$sha"
