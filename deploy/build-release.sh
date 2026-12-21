#!/usr/bin/env bash
# Bangun paket rilis SakuStok yang deterministik untuk satu commit.
# Paket luar berisi <SHA>.tar dan SHA256SUMS, siap dikirim ke kunci deploy (release-command.sh).
#
# Determinisme: commit yang sama dengan public/build yang isinya sama selalu menghasilkan
# byte yang sama, di mesin mana pun dan kapan pun.
#   - isi <SHA>.tar dari `git archive` (mtime = commit, urutan tetap);
#   - public/build ditambahkan dengan urutan LC_ALL=C, mtime tetap, owner 0/0, mode 0644,
#     sehingga timestamp dan izin berkas dari build Vite tidak ikut masuk;
#   - paket luar dibuat dengan --sort=name, --mtime, --owner/--group 0, --numeric-owner;
#   - _GNU_SOURCE dihapus agar GNU tar menulis uid/gid 0 tanpa nama user/group,
#     sehingga arsip sama antar mesin walau nama user berbeda.
#
# Pemakaian (dari root repo, setelah `npm run build`):
#   deploy/build-release.sh [--out DIR]
# Hasil: DIR/<SHA>.tar, DIR/SHA256SUMS, DIR/release.tar (default DIR = direktori kerja).
# SOURCE_DATE_EPOCH boleh diisi untuk menimpa mtime commit.
set -Eeuo pipefail

# Tanpa _GNU_SOURCE, GNU tar tidak menulis nama user/group ke header (hanya uid/gid).
unset _GNU_SOURCE

out=""
while [ "$#" -gt 0 ]; do
    case "$1" in
        --out) [ "$#" -ge 2 ] || { echo "Ditolak: --out butuh direktori" >&2; exit 1; }; out="$2"; shift 2 ;;
        -h|--help) sed -n '2,17p' "$0"; exit 0 ;;
        *) echo "Ditolak: argumen tidak dikenal: $1" >&2; exit 1 ;;
    esac
done

fail() { printf 'Ditolak: %s\n' "$*" >&2; exit 1; }

repo="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)" || fail "bukan repo git"
cd "$repo"
sha="$(git rev-parse HEAD)"
epoch="${SOURCE_DATE_EPOCH:-$(git log -1 --format=%ct "$sha")}"
case "$epoch" in ''|*[!0-9]*) fail "SOURCE_DATE_EPOCH harus bilangan bulat detik" ;; esac
[ -d public/build ] || fail "public/build tidak ada; jalankan npm run build dulu"

[ -n "$out" ] || out="$(pwd)"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# public/build: hanya berkas biasa, diurutkan byte demi byte, tanpa metadata dari build.
if find public/build ! -type f ! -type d | grep -q .; then
    fail "public/build memuat symlink atau berkas khusus"
fi
[ -s public/build/manifest.json ] || fail "manifest Vite tidak ada atau kosong; jalankan npm run build dulu"
(cd public/build && find . -type f -print0 | LC_ALL=C sort -z) > "$work/build-files.z"
[ -s "$work/build-files.z" ] || fail "public/build kosong"
mapfile -d '' build_files < "$work/build-files.z"

# --append menulis sebelum penanda akhir git archive. Menempelkan dua tar mentah
# membuat pembaca standar berhenti sebelum mencapai manifest dan aset Vite.
git archive --format=tar "$sha" > "$work/$sha.tar"
tar --append --file="$work/$sha.tar" --format=gnu --mtime="@$epoch" \
    --owner=0 --group=0 --numeric-owner --no-recursion --mode=0644 \
    --transform='s|^\./|public/build/|' -C public/build "${build_files[@]}"

# Paket luar: dua berkas, urutan tetap, owner 0/0, mtime tetap.
printf '%s  %s.tar\n' "$(sha256sum "$work/$sha.tar" | cut -d' ' -f1)" "$sha" > "$work/SHA256SUMS"
tar --format=gnu --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner \
    -C "$work" -cf "$work/release.tar" "$sha.tar" SHA256SUMS

install -m 644 "$work/$sha.tar" "$out/$sha.tar"
install -m 644 "$work/SHA256SUMS" "$out/SHA256SUMS"
install -m 644 "$work/release.tar" "$out/release.tar"

printf 'SHA: %s\n' "$sha"
printf 'SOURCE_DATE_EPOCH: %s\n' "$epoch"
printf '%s\n' "$(sha256sum "$out/$sha.tar")"
printf '%s\n' "$(sha256sum "$out/release.tar")"
