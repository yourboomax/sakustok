#!/usr/bin/env bash
# Uji skrip deploy SakuStok tanpa server dan tanpa kredensial.
#
#   bash deploy/test-release.sh
#
# 1. Determinisme: deploy/build-release.sh dijalankan dua kali untuk commit yang sama,
#    dengan timestamp public/build yang berbeda, lalu sha256 dibandingkan.
# 2. Ekstraksi: tar biasa harus memulihkan aplikasi, manifest dan semua aset Vite.
# 3. Keamanan: release-command.sh dijalankan sebagai forced command di HOME sementara;
#    path traversal, symlink, checksum, rahasia, rerun identik, dan arsip berbeda untuk
#    SHA yang sama semuanya harus ditolak atau diterima sesuai aturan.
#
# Memerlukan: bash, git, GNU tar, sha256sum, base64, awk, grep, Python 3, dan php (hanya untuk
# memeriksa urutan: arsip yang sah harus diterima lalu berhenti di skrip instalasi).
set -Eeuo pipefail
export TZ=UTC

repo="$(cd "$(dirname "$0")/.." && pwd)"
cd "$repo"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0

pass() { printf '  ok   %s\n' "$*"; }
bad() { printf '  GAGAL %s\n' "$*" >&2; failures=$((failures + 1)); }
sha_of() { sha256sum "$1" | cut -d' ' -f1; }

# --- 1. Determinisme -----------------------------------------------------------
printf 'Determinisme arsip rilis\n'
[ -d public/build ] || { echo "public/build tidak ada; jalankan npm run build dulu" >&2; exit 1; }
deploy/build-release.sh --out "$work/first" >/dev/null
# Ubah timestamp berkas hasil build, lalu pulihkan, agar build kedua terbukti tidak bergantung mtime.
find public/build -type f -printf '%T@ %p\0' > "$work/mtimes"
find public/build -exec touch -d '2001-02-03 04:05:06' {} +
deploy/build-release.sh --out "$work/second" >/dev/null
while IFS= read -r -d '' line; do
    touch -d "@${line%% *}" "${line#* }"
done < "$work/mtimes"
[ "$(sha_of "$work/first/release.tar")" = "$(sha_of "$work/second/release.tar")" ] \
    && pass "dua build memberi release.tar identik: $(sha_of "$work/first/release.tar")" \
    || bad "release.tar berbeda antar build"
[ "$(cat "$work/first/SHA256SUMS")" = "$(cat "$work/second/SHA256SUMS")" ] \
    && pass "SHA256SUMS identik" || bad "SHA256SUMS berbeda"
# Mtime commit, bukan waktu build, harus menjadi timestamp entri.
epoch="$(git log -1 --format=%ct HEAD)"
tar -tvf "$work/first/release.tar" | grep -q "$(date -u -d "@$epoch" '+%Y-%m-%d')" \
    && pass "timestamp entri memakai commit ($epoch)" || bad "timestamp entri bukan mtime commit"

# --- 2. Jalur ekstraksi yang dipakai release-command.sh dan remote-release.sh ---
printf 'Ekstraksi paket rilis\n'
sha="$(git rev-parse HEAD)"
mkdir "$work/package" "$work/installed"
tar -xf "$work/first/release.tar" -C "$work/package"
(cd "$work/package" && sha256sum -c SHA256SUMS)
tar -tf "$work/package/$sha.tar" > "$work/entries.txt"
tar -xf "$work/package/$sha.tar" -C "$work/installed"
for file in artisan bootstrap/app.php public/index.php; do
    git show "$sha:$file" | cmp - "$work/installed/$file"
done
pass "berkas aplikasi hasil ekstraksi sama dengan commit"

python_bin="$(command -v python3 || command -v python)"
"$python_bin" - "$work/entries.txt" "$work/installed" <<'PY'
from collections import Counter
import json
from pathlib import Path
import sys

entries = Counter(Path(line) for line in Path(sys.argv[1]).read_text().splitlines())
installed = Path(sys.argv[2])
root = Path("public/build")
manifest = root / "manifest.json"
if entries[manifest] != 1:
    sys.exit(f"GAGAL: {manifest} harus muncul tepat sekali, ditemukan {entries[manifest]}")
for source in root.rglob("*"):
    if source.is_file() and (entries[source] != 1 or (installed / source).read_bytes() != source.read_bytes()):
        sys.exit(f"GAGAL: aset hilang, ganda atau berbeda: {source}")
assets = json.loads((installed / manifest).read_text())
for entry, suffix in [("resources/css/app.css", ".css"), ("resources/js/app.js", ".js")]:
    if not assets[entry]["file"].endswith(suffix):
        sys.exit(f"GAGAL: tipe aset tidak sesuai: {entry}")
for item in assets.values():
    for name in [item["file"], *item.get("css", []), *item.get("assets", [])]:
        path = root / name
        if not path.is_relative_to(root) or ".." in path.parts or not path.is_file() or not path.stat().st_size:
            sys.exit(f"GAGAL: referensi manifest tidak valid: {name}")
print("  ok   satu manifest, CSS, JS dan seluruh aset Vite identik setelah ekstraksi standar")
PY

# --- 3. Keamanan release-command.sh ---------------------------------------------
printf 'Keamanan release-command.sh\n'
# release-command.sh memakai install -d -m dan install -m, yang tidak bisa mengatur
# izin pada sistem berkas Windows (FAT/NTFS lewat Git Bash). Di sana bagian ini
# dilewati dengan alasan jelas; jalankan di Linux (CI) untuk pemeriksaan penuh.
if [ "$(uname -o 2>/dev/null || true)" = Msys ]; then
    printf '  lewati: install -m tidak didukung di Windows; jalankan di Linux/CI\n'
else
php="$(command -v php || true)"
command_script="$repo/deploy/release-command.sh"
good="$work/first/$sha.tar"

# Paket luar (SHA.tar + SHA256SUMS) dengan tar yang sama seperti workflow.
pack() { # pack <direktori-isi> <berkas-keluaran>
    tar --format=gnu --sort=name --mtime=@"$epoch" --owner=0 --group=0 --numeric-owner \
        -C "$1" -cf "$2" "$sha.tar" SHA256SUMS
}
stage() { # stage <nama> : direktori baru berisi arsip rilis dari good
    local dir="$work/pkg-$1"
    mkdir -p "$dir"
    cp "$good" "$dir/$sha.tar"
    printf '%s  %s.tar\n' "$(sha_of "$dir/$sha.tar")" "$sha" > "$dir/SHA256SUMS"
    printf '%s' "$dir"
}

expect_reject() { # expect_reject <nama> <pola pesan> <paket> [HOME yang sudah ada]
    local out
    # Workflow mengirim paket sebagai base64 lewat SSH; tiru bentuk itu.
    # Default: HOME bersih agar arsip tersimpan dari kasus lain tidak mengganggu.
    [ "$#" -ge 4 ] || fresh_home "$1"
    local target_home="${4:-$fresh_home_dir}"
    if out="$(base64 < "$3" | HOME="$target_home" bash "$command_script" 2>&1)"; then
        bad "$1: paket diterima padahal harus ditolak"
    elif printf '%s' "$out" | grep -q "$2"; then
        pass "$1 ditolak: $(printf '%s' "$out" | grep -o "$2" | head -1)"
    else
        bad "$1: ditolak dengan pesan tak terduga: $out"
    fi
}

# HOME bersih untuk setiap kasus, supaya arsip tersimpan dari kasus lain tidak
# mengganggu dan tiap kasus diuji dari keadaan kosong.
fresh_home() {
    fresh_home_dir="$work/home-$(printf '%s' "$1" | tr -c 'a-zA-Z0-9' '-')"
    rm -rf "$fresh_home_dir"
    mkdir -p "$fresh_home_dir/sakustok" "$fresh_home_dir/.sakustok" "$fresh_home_dir/deploy-releases-sakustok"
    printf 'APP_KEY=uji\n' > "$fresh_home_dir/sakustok/.env"
}

# append_member <arsip> <direktori> <nama entri>: tambahkan satu entri ke tar.
# Blok akhir arsip lama dibuang lebih dulu: pembaca tar berhenti pada blok nol pertama,
# sehingga entri yang ditempel setelahnya tidak akan terbaca.
append_member() {
    tar --format=gnu --mtime=@"$epoch" --owner=0 --group=0 --numeric-owner -C "$2" -cf "$work/member.tar" "$3"
    python3 - "$1" "$work/member.tar" <<'PY'
import sys
data = open(sys.argv[1], 'rb').read()
offset = 0
while offset + 512 <= len(data) and data[offset:offset + 512] != b'\0' * 512:
    size = int(data[offset + 124:offset + 136].strip(b'\0 ') or b'0', 8)
    offset += 512 + ((size + 511) // 512) * 512
member = open(sys.argv[2], 'rb').read()
if member.endswith(b'\0' * 1024):
    member = member[:-1024]
open(sys.argv[1], 'wb').write(data[:offset] + member)
PY
    rm -f "$work/member.tar"
}

# Path traversal: nama ../ di header tar. tar menormalkan ../ saat menulis, jadi
# header dibuat ulang: nama diisi ../ lalu checksum dihitung ulang.
fresh_home traversal
dir="$(stage traversal)"
mkdir -p "$work/evil" && printf 'x\n' > "$work/evil.txt"
tar --format=gnu --mtime=@"$epoch" --owner=0 --group=0 --numeric-owner -C "$work" -cf "$work/evil.tar" evil.txt
python3 - "$work/evil.tar" "$dir/$sha.tar" <<'PY'
import sys
member = bytearray(open(sys.argv[1], 'rb').read())
name = b'../evil.txt'
member[0:100] = name.ljust(100, b'\0')
member[345:500] = b'\0' * 155
chks = sum(member[0:512]) - sum(member[148:156]) + 8 * 32
member[148:156] = ('%06o' % chks).encode() + b'\0 '
member = bytes(member)
while member.endswith(b'\0' * 512):          # buang blok akhir, padding isi tetap
    member = member[:-512]
data = open(sys.argv[2], 'rb').read()
offset = 0
while offset + 512 <= len(data) and data[offset:offset + 512] != b'\0' * 512:
    size = int(data[offset + 124:offset + 136].strip(b'\0 ') or b'0', 8)
    offset += 512 + ((size + 511) // 512) * 512
open(sys.argv[2], 'wb').write(data[:offset] + member)
PY
printf '%s  %s.tar\n' "$(sha_of "$dir/$sha.tar")" "$sha" > "$dir/SHA256SUMS"
pack "$dir" "$work/traversal.tar"
expect_reject "path traversal" "path tidak aman" "$work/traversal.tar"

# Symlink di dalam arsip rilis. Sebagian sistem (mis. Windows tanpa izin symlink)
# tidak bisa membuat symlink; uji itu dilewati dengan alasan jelas, bukan gagal.
if ln -s ../../etc/passwd "$work/link-target" 2>/dev/null; then
    dir="$(stage symlink)"
    append_member "$dir/$sha.tar" "$work" link-target
    printf '%s  %s.tar\n' "$(sha_of "$dir/$sha.tar")" "$sha" > "$dir/SHA256SUMS"
    pack "$dir" "$work/symlink.tar"
    expect_reject "symlink" "symlink atau tipe berkas khusus" "$work/symlink.tar"
else
    printf '  lewati symlink: sistem ini tidak mengizinkan pembuatan symlink\n'
fi

# Checksum tidak cocok.
dir="$(stage checksum)"
printf 'rusak\n' >> "$dir/$sha.tar"
pack "$dir" "$work/checksum.tar"
expect_reject "checksum salah" "Checksum paket tidak cocok" "$work/checksum.tar"

# Rahasia (.env) di dalam arsip rilis.
dir="$(stage rahasia)"
mkdir -p "$work/env" && printf 'RAHASIA=1\n' > "$work/env/.env"
append_member "$dir/$sha.tar" "$work/env" .env
printf '%s  %s.tar\n' "$(sha_of "$dir/$sha.tar")" "$sha" > "$dir/SHA256SUMS"
pack "$dir" "$work/rahasia.tar"
expect_reject "file .env" "rahasia atau data runtime" "$work/rahasia.tar"

# Paket dengan tiga berkas, bukan dua.
dir="$(stage tiga)"
printf 'tambahan\n' > "$work/extra"
tar --format=gnu --sort=name --mtime=@"$epoch" --owner=0 --group=0 --numeric-owner \
    -C "$dir" -cf "$work/nama.tar" "$sha.tar" SHA256SUMS
append_member "$work/nama.tar" "$work" extra
expect_reject "tiga berkas" "Paket harus memuat tepat dua berkas" "$work/nama.tar"

# Paket sah: diterima, lalu berhenti di skrip instalasi (bukan gagal validasi).
if [ -n "$php" ]; then
    fresh_home sah
    base64 < "$work/first/release.tar" | HOME="$fresh_home_dir" PHP_BIN="$php" bash "$command_script" > "$work/good.log" 2>&1 || true
    grep -q "Paket rilis terverifikasi: $sha" "$work/good.log" \
        && pass "paket sah lolos validasi dan checksum" || bad "paket sah ditolak: $(cat "$work/good.log")"
    grep -q "GAGAL\|Ditolak" "$work/good.log" \
        && bad "instalasi gagal setelah validasi: $(cat "$work/good.log")" \
        || pass "skrip instalasi berhenti dengan rapi tanpa server sungguhan"
else
    printf '  lewati paket sah: php tidak tersedia di PATH\n'
fi

# Rerun identik lolos (pesan verifikasi yang sama, bukan penolakan).
base64 < "$work/first/release.tar" | HOME="$fresh_home_dir" bash "$command_script" > "$work/rerun.log" 2>&1 || true
grep -q "Paket rilis terverifikasi: $sha" "$work/rerun.log" \
    && pass "rerun dengan isi identik lolos" || bad "rerun identik ditolak"

# Arsip berbeda untuk SHA yang sama: ditolak dengan pesan yang menjelaskan sebabnya.
# HOME dipakai ulang dari kasus sah di atas, yang sudah menyimpan arsip untuk SHA ini.
dir="$(stage berbeda)"
printf 'tambahan\n' >> "$dir/$sha.tar"
printf '%s  %s.tar\n' "$(sha_of "$dir/$sha.tar")" "$sha" > "$dir/SHA256SUMS"
pack "$dir" "$work/berbeda.tar"
expect_reject "arsip berbeda untuk SHA sama" "sudah memiliki arsip berbeda" "$work/berbeda.tar" "$fresh_home_dir"

fi

printf '\n'
if [ "$failures" -ne 0 ]; then
    printf '%s uji gagal\n' "$failures" >&2
    exit 1
fi
printf 'Semua uji deploy lolos\n'
