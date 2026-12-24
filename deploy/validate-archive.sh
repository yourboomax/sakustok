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

# Pada penolakan apa pun, hapus envelope yang sempat diekstrak agar tidak ada artefak rilis
# yang tertinggal. Pada sukses, envelope dipertahankan untuk release-command.sh.
ENV_DIR=""
cleanup_on_failure() {
    local rc=$?
    if [ "$rc" -ne 0 ] && [ -n "$ENV_DIR" ]; then
        rm -rf "$ENV_DIR"
    fi
    exit "$rc"
}
trap cleanup_on_failure EXIT

# Pemindai header TAR 512-byte. Ada dua implementasi setara (PHP dan Python) yang wajib
# memberi keputusan dan pesan identik; test-release.sh menjalankan seluruh fixture di keduanya.
# Kebijakan header (fail-closed), berlaku untuk paket luar dan arsip rilis:
#   - magic GNU "ustar  \0" pada offset 257 (format build-release.sh --format=gnu);
#   - typeflag pada offset 156 dari allowlist: paket luar '0'/NUL, arsip rilis '0'/NUL/'5'.
#     Sparse 'S', PAX 'x'/'g', nama/tautan panjang GNU 'L'/'K', hardlink '1', symlink '2',
#     device '3'/'4', FIFO '6', contiguous '7', dumpdir 'D', volume 'V', multivolume 'M',
#     'N' dan tipe tak dikenal ditolak tanpa bergantung pada huruf keluaran `tar -tv`;
#   - linkname (offset 157-256), uname/gname/devmajor/devminor (offset 265-344) dan area
#     ekstensi GNU (offset 345-511: atime, ctime, peta sparse, isextended, realsize) wajib NUL;
#   - field numerik wajib berbentuk kanonik persis seperti keluaran GNU tar --format=gnu:
#     mode/uid/gid 7 digit oktal + NUL, size/mtime 11 digit oktal + NUL, checksum 6 digit
#     oktal + NUL + spasi. Tanpa trim, spasi atau NUL di depan, dan tanpa base-256, sehingga
#     pemindai dan GNU tar tidak mungkin menafsirkan ukuran secara berbeda;
#   - nama tidak kosong dan seluruh byte setelah NUL pertama wajib NUL, direktori wajib
#     berakhiran "/" dan berukuran 0, berkas biasa tidak boleh berakhiran "/";
#   - konten entri tidak melewati akhir berkas, EOF minimal dua blok nol dan tidak ada
#     byte bukan nol setelahnya.
# Karena header PAX dan GNU long-name ditolak, GNU tar membaca nama dan ukuran dari header
# ustar yang sama dengan pemindai. Daftar nama dan ukuran hasil pemindaian kemudian
# dicocokkan dengan `tar -tf`/`tar -tvf`; perbedaan apa pun membuat paket ditolak.
#
# VALIDATE_ARCHIVE_SCANNER=auto|php|python hanya memilih di antara dua pemindai setara
# (dipakai test-release.sh untuk menguji kedua jalur). Nilai lain ditolak, dan pemindai
# yang diminta tetapi tidak tersedia membuat validasi gagal tertutup.
SCAN_MODE="${VALIDATE_ARCHIVE_SCANNER:-auto}"
SCAN_PHP=""
SCAN_PY=""
find_scan_php() {
    if [ -x /usr/local/bin/php ]; then
        SCAN_PHP="/usr/local/bin/php"
    elif command -v php >/dev/null 2>&1; then
        SCAN_PHP="$(command -v php)"
    fi
}
find_scan_python() {
    local cand
    for cand in python3 python; do
        if command -v "$cand" >/dev/null 2>&1 && "$cand" -I -c "import sys" >/dev/null 2>&1; then
            SCAN_PY="$cand"
            break
        fi
    done
}
case "$SCAN_MODE" in
    auto)
        find_scan_php
        [ -n "$SCAN_PHP" ] || find_scan_python
        ;;
    php)
        find_scan_php
        [ -n "$SCAN_PHP" ] || fail "Pemindai PHP diminta tetapi php tidak tersedia"
        ;;
    python)
        find_scan_python
        [ -n "$SCAN_PY" ] || fail "Pemindai Python diminta tetapi python3/python tidak tersedia"
        ;;
    *) fail "VALIDATE_ARCHIVE_SCANNER tidak valid (auto, php, atau python)" ;;
esac
[ -n "$SCAN_PHP" ] || [ -n "$SCAN_PY" ] || fail "Pemeriksa struktur blok TAR (php/python3) tidak tersedia"

# verify_tar_structure <tar> <label> <outer|inner> <prefix-keluaran>
# Pada sukses menulis <prefix>.names dan <prefix>.sizes (satu entri per baris, urutan header).
verify_tar_structure() {
    local tar_path="$1"
    local label="$2"
    local scan_kind="$3"
    local out_prefix="$4"
    local reason rc=0
    case "$scan_kind" in outer|inner) ;; *) fail "Jenis pemindaian tidak valid" ;; esac
    rm -f "$out_prefix.names" "$out_prefix.sizes" "$out_prefix.err"
    if [ -n "$SCAN_PHP" ]; then
        "$SCAN_PHP" -r '
            function scan_fail($msg) { fwrite(STDERR, $msg . "\n"); exit(1); }
            $path = $argv[1];
            $kind = $argv[2];
            $out = $argv[3];
            $allowed = $kind === "outer" ? array("0", "\0") : array("0", "\0", "5");
            $fh = @fopen($path, "rb");
            if (! $fh) { scan_fail("tidak dapat membuka berkas"); }
            $stat = fstat($fh);
            $total = $stat["size"];
            if ($total < 1024 || ($total % 512) !== 0) { scan_fail("ukuran bukan kelipatan 512 byte"); }
            $zeroBlock = str_repeat("\0", 512);
            $offset = 0;
            $sawEof = false;
            $eofBlocks = 0;
            $names = "";
            $sizes = "";
            while ($offset < $total) {
                $blk = fread($fh, 512);
                if ($blk === false || strlen($blk) !== 512) { scan_fail("header tar terpotong"); }
                if ($sawEof) {
                    if ($blk !== $zeroBlock) { scan_fail("ditemukan data tersembunyi setelah blok EOF pada offset $offset"); }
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
                $chk = substr($blk, 148, 8);
                if (strspn($chk, "01234567") !== 6 || substr($chk, 6) !== "\0 ") { scan_fail("checksum header tar tidak kanonik pada offset $offset"); }
                $unsigned = 0;
                for ($i = 0; $i < 512; $i++) {
                    $unsigned += ($i >= 148 && $i < 156) ? 32 : ord($blk[$i]);
                }
                if ($unsigned !== octdec(substr($chk, 0, 6))) { scan_fail("checksum header tar tidak cocok pada offset $offset"); }
                if (substr($blk, 257, 8) !== "ustar  \0") { scan_fail("magic header tar bukan GNU pada offset $offset"); }
                $type = $blk[156];
                if (! in_array($type, $allowed, true)) { scan_fail(sprintf("tipe entri tar tidak diizinkan (typeflag 0x%02x) pada offset %d", ord($type), $offset)); }
                if (strspn(substr($blk, 157, 100), "\0") !== 100) { scan_fail("linkname header tar tidak kosong pada offset $offset"); }
                if (strspn(substr($blk, 265, 80), "\0") !== 80) { scan_fail("uname, gname atau nomor device header tar tidak kosong pada offset $offset"); }
                if (strspn(substr($blk, 345, 167), "\0") !== 167) { scan_fail("area ekstensi GNU (sparse/realsize/atime) tidak kosong pada offset $offset"); }
                foreach (array(array("mode", 100, 7), array("uid", 108, 7), array("gid", 116, 7), array("size", 124, 11), array("mtime", 136, 11)) as $field) {
                    $raw = substr($blk, $field[1], $field[2] + 1);
                    if (strspn($raw, "01234567") !== $field[2] || $raw[$field[2]] !== "\0") { scan_fail("field " . $field[0] . " header tar tidak kanonik pada offset $offset"); }
                }
                $size = octdec(substr($blk, 124, 11));
                $nameField = substr($blk, 0, 100);
                $nul = strpos($nameField, "\0");
                $name = $nul === false ? $nameField : substr($nameField, 0, $nul);
                if ($name === "") { scan_fail("nama entri tar kosong pada offset $offset"); }
                if ($nul !== false && strspn($nameField, "\0", $nul) !== 100 - $nul) { scan_fail("nama entri tar memuat byte setelah NUL pada offset $offset"); }
                $isDirName = substr($name, -1) === "/";
                if ($type === "5" && (! $isDirName || $size !== 0)) { scan_fail("entri direktori tar harus berakhiran / dan berukuran 0 pada offset $offset"); }
                if ($type !== "5" && $isDirName) { scan_fail("entri berkas tar berakhiran / pada offset $offset"); }
                $skip = intdiv($size + 511, 512) * 512;
                if ($offset + 512 + $skip > $total) { scan_fail("konten entri tar terpotong pada offset $offset"); }
                if ($skip > 0 && fseek($fh, $skip, SEEK_CUR) !== 0) { scan_fail("gagal melewati konten entri tar"); }
                $names .= $name . "\n";
                $sizes .= $size . "\n";
                $offset += 512 + $skip;
            }
            fclose($fh);
            if (! $sawEof || $eofBlocks < 2) { scan_fail("penanda EOF tar (minimal dua blok nol) tidak lengkap"); }
            if (file_put_contents($out . ".names", $names) === false || file_put_contents($out . ".sizes", $sizes) === false) {
                scan_fail("gagal menulis daftar hasil pemindaian");
            }
        ' "$tar_path" "$scan_kind" "$out_prefix" 2> "$out_prefix.err" || rc=$?
    else
        # -I: mode terisolasi, direktori kerja dan PYTHON* tidak memengaruhi modul yang dimuat.
        "$SCAN_PY" -I - "$tar_path" "$scan_kind" "$out_prefix" 2> "$out_prefix.err" <<'PY' || rc=$?
import os, sys

path, kind, out = sys.argv[1], sys.argv[2], sys.argv[3]
allowed = (b"0", b"\0") if kind == "outer" else (b"0", b"\0", b"5")
OCTAL_DIGITS = b"01234567"


def canonical(field, digits, tail):
    # Bentuk persis keluaran GNU tar --format=gnu: digit oktal berjumlah tetap lalu terminator.
    return (len(field) == digits + len(tail)
            and all(c in OCTAL_DIGITS for c in field[:digits])
            and field[digits:] == tail)


def scan_fail(msg):
    sys.stderr.write(msg + "\n")
    sys.exit(1)


try:
    total = os.path.getsize(path)
    fh = open(path, "rb")
except OSError:
    scan_fail("tidak dapat membuka berkas")
if total < 1024 or total % 512 != 0:
    scan_fail("ukuran bukan kelipatan 512 byte")

zero = b"\0" * 512
offset = 0
saw_eof = False
eof_blocks = 0
names = []
sizes = []
with fh:
    while offset < total:
        blk = fh.read(512)
        if len(blk) != 512:
            scan_fail("header tar terpotong")
        if saw_eof:
            if blk != zero:
                scan_fail("ditemukan data tersembunyi setelah blok EOF pada offset %d" % offset)
            eof_blocks += 1
            offset += 512
            continue
        if blk == zero:
            saw_eof = True
            eof_blocks = 1
            offset += 512
            continue
        chk = blk[148:156]
        if not canonical(chk, 6, b"\0 "):
            scan_fail("checksum header tar tidak kanonik pada offset %d" % offset)
        actual = sum(32 if 148 <= i < 156 else blk[i] for i in range(512))
        if actual != int(chk[:6], 8):
            scan_fail("checksum header tar tidak cocok pada offset %d" % offset)
        if blk[257:265] != b"ustar  \0":
            scan_fail("magic header tar bukan GNU pada offset %d" % offset)
        typeflag = blk[156:157]
        if typeflag not in allowed:
            scan_fail("tipe entri tar tidak diizinkan (typeflag 0x%02x) pada offset %d" % (blk[156], offset))
        if blk[157:257].count(b"\0") != 100:
            scan_fail("linkname header tar tidak kosong pada offset %d" % offset)
        if blk[265:345].count(b"\0") != 80:
            scan_fail("uname, gname atau nomor device header tar tidak kosong pada offset %d" % offset)
        if blk[345:512].count(b"\0") != 167:
            scan_fail("area ekstensi GNU (sparse/realsize/atime) tidak kosong pada offset %d" % offset)
        for field_name, field_off, digits in (("mode", 100, 7), ("uid", 108, 7), ("gid", 116, 7), ("size", 124, 11), ("mtime", 136, 11)):
            if not canonical(blk[field_off:field_off + digits + 1], digits, b"\0"):
                scan_fail("field %s header tar tidak kanonik pada offset %d" % (field_name, offset))
        size = int(blk[124:135], 8)
        name_field = blk[0:100]
        nul = name_field.find(b"\0")
        name = name_field if nul < 0 else name_field[:nul]
        if not name:
            scan_fail("nama entri tar kosong pada offset %d" % offset)
        if nul >= 0 and name_field[nul:].count(b"\0") != 100 - nul:
            scan_fail("nama entri tar memuat byte setelah NUL pada offset %d" % offset)
        is_dir_name = name.endswith(b"/")
        if typeflag == b"5" and (not is_dir_name or size != 0):
            scan_fail("entri direktori tar harus berakhiran / dan berukuran 0 pada offset %d" % offset)
        if typeflag != b"5" and is_dir_name:
            scan_fail("entri berkas tar berakhiran / pada offset %d" % offset)
        skip = ((size + 511) // 512) * 512
        if offset + 512 + skip > total:
            scan_fail("konten entri tar terpotong pada offset %d" % offset)
        fh.seek(skip, os.SEEK_CUR)
        names.append(name + b"\n")
        sizes.append(b"%d\n" % size)
        offset += 512 + skip

if not saw_eof or eof_blocks < 2:
    scan_fail("penanda EOF tar (minimal dua blok nol) tidak lengkap")
try:
    with open(out + ".names", "wb") as f:
        f.write(b"".join(names))
    with open(out + ".sizes", "wb") as f:
        f.write(b"".join(sizes))
except OSError:
    scan_fail("gagal menulis daftar hasil pemindaian")
PY
    fi
    if [ "$rc" -ne 0 ]; then
        reason="$("$TR_BIN" -d '\r' < "$out_prefix.err" 2>/dev/null | head -n 1 || true)"
        rm -f "$out_prefix.names" "$out_prefix.sizes"
        fail "$label ditolak pemindai header TAR: ${reason:-struktur TAR rusak}"
    fi
    [ -f "$out_prefix.names" ] && [ -f "$out_prefix.sizes" ] || fail "$label: hasil pemindaian header TAR tidak lengkap"
}

# verify_scan_matches_tar <label> <prefix-keluaran> <daftar tar -tf literal> <daftar tar -tvf>
# Memastikan GNU tar membaca nama, jumlah dan ukuran entri yang sama dengan pemindai header.
verify_scan_matches_tar() {
    local label="$1" out_prefix="$2" list="$3" verbose="$4"
    cmp -s "$out_prefix.names" "$list" || fail "$label: daftar entri tidak konsisten antara pemindai header dan GNU tar"
    "$AWK_BIN" '{ print $3 }' "$verbose" | cmp -s - "$out_prefix.sizes" \
        || fail "$label: ukuran entri tidak konsisten antara pemindai header dan GNU tar"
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

# 1. Validasi header (typeflag, magic, checksum, ukuran), EOF & envelope package.tar sebelum
#    ekstraksi apa pun (tanpa /dev/fd agar kompatibel dengan hosting).
verify_tar_structure "$PACKAGE" "Paket" outer "$WORK/scan_env"

"$TAR_BIN" --quoting-style=literal -tf "$PACKAGE" > "$WORK/env_entries.txt" || fail "Paket tar tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tf "$PACKAGE" > "$WORK/env_entries.esc" || fail "Daftar escape paket tar tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape --numeric-owner -tvf "$PACKAGE" > "$WORK/env_verbose.txt" || fail "Metadata paket tar tidak dapat dibaca"

cmp -s "$WORK/env_entries.txt" "$WORK/env_entries.esc" || fail "Paket memuat nama berkas dengan karakter khusus atau baris baru"
env_line_count="$("$WC_BIN" -l < "$WORK/env_entries.txt" | "$TR_BIN" -d ' ')"
env_verb_count="$("$WC_BIN" -l < "$WORK/env_verbose.txt" | "$TR_BIN" -d ' ')"
[ "$env_line_count" -eq "$env_verb_count" ] || fail "Paket memuat nama berkas dengan karakter baris baru"
[ "$env_line_count" -eq 2 ] || fail "Paket harus memuat tepat dua berkas"
verify_scan_matches_tar "Paket" "$WORK/scan_env" "$WORK/env_entries.txt" "$WORK/env_verbose.txt"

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

# SHA256SUMS harus persis satu baris "<64 hex>  <sha>.tar" diakhiri LF (111 byte, tanpa teks lain).
[ "$("$STAT_BIN" -c %s "$ENV_DIR/SHA256SUMS")" -eq 111 ] || fail "Checksum harus tepat satu baris"
[ "$("$WC_BIN" -l < "$ENV_DIR/SHA256SUMS" | "$TR_BIN" -d ' ')" -eq 1 ] || fail "Checksum harus tepat satu baris"
"$GREP_BIN" -Eq "^[0-9a-f]{64}  ${sha}\\.tar$" "$ENV_DIR/SHA256SUMS" || fail "Checksum menyebut berkas yang salah"
(cd "$ENV_DIR" && "$SHA256_BIN" -c --strict --quiet SHA256SUMS) || fail "Checksum paket tidak cocok"

# 2. Validasi struktur EOF, metadata, izin, dan seluruh path di dalam arsip rilis SHA.tar secara fail-closed.
archive="$ENV_DIR/$archive_name"
verify_tar_structure "$archive" "Arsip rilis" inner "$WORK/scan_inner"

"$TAR_BIN" --quoting-style=literal -tf "$archive" > "$WORK/paths.txt" || fail "Arsip rilis tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape -tf "$archive" > "$WORK/paths.esc" || fail "Daftar escape arsip rilis tidak dapat dibaca"
"$TAR_BIN" --quoting-style=escape --numeric-owner -tvf "$archive" > "$WORK/paths_verbose.txt" || fail "Metadata arsip rilis tidak dapat dibaca"

line_count="$("$WC_BIN" -l < "$WORK/paths.txt" | "$TR_BIN" -d ' ')"
esc_count="$("$WC_BIN" -l < "$WORK/paths.esc" | "$TR_BIN" -d ' ')"
verb_count="$("$WC_BIN" -l < "$WORK/paths_verbose.txt" | "$TR_BIN" -d ' ')"
[ "$esc_count" -gt 0 ] || fail "Arsip rilis kosong"
cmp -s "$WORK/paths.txt" "$WORK/paths.esc" || fail "Arsip rilis memuat nama berkas dengan karakter khusus atau baris baru"
[ "$line_count" -eq "$esc_count" ] && [ "$line_count" -eq "$verb_count" ] || fail "Arsip rilis memuat nama berkas dengan karakter baris baru"
verify_scan_matches_tar "Arsip rilis" "$WORK/scan_inner" "$WORK/paths.txt" "$WORK/paths_verbose.txt"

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
