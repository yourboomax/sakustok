#!/usr/bin/env bash
# Bangun paket rilis SakuStok yang deterministik untuk satu commit.
# Paket luar berisi <SHA>.tar dan SHA256SUMS, siap dikirim ke kunci deploy (release-command.sh).
#
# Determinisme & keutuhan arsip:
#   - git archive diekstrak ke direktori staging lalu digabung dengan public/build;
#   - seluruh pohon staging dikemas ulang menjadi SATU arsip GNU tar utuh (tanpa cat >>,
#     sehingga tidak ada blok EOF nol di tengah arsip yang menyembunyikan public/build);
#   - metadata diseragamkan: --format=gnu, --sort=name, mtime commit/SOURCE_DATE_EPOCH,
#     owner/group 0/0, --numeric-owner, mode u=rwX,go=rX (artisan tetap 0755);
#   - _GNU_SOURCE dihapus agar GNU tar menulis uid/gid 0 tanpa nama user/group.
#
# Pemakaian (dari root repo, setelah `npm run build`):
#   deploy/build-release.sh [--out DIR]
# Hasil: DIR/<SHA>.tar, DIR/SHA256SUMS, DIR/release.tar (default DIR = direktori kerja).
# SOURCE_DATE_EPOCH boleh diisi untuk menimpa mtime commit.
set -Eeuo pipefail

export LC_ALL=C
export TZ=UTC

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

TAR_BIN="${TAR_BIN:-tar}"
"$TAR_BIN" --version | grep -q 'GNU tar' || fail "Memerlukan GNU tar untuk arsip deterministik"

repo="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)" || fail "bukan repo git"
cd "$repo"
sha="$(git rev-parse HEAD)"
[ "${#sha}" -eq 40 ] || fail "SHA harus 40 karakter heksadesimal huruf kecil"
case "$sha" in *[!0-9a-f]*) fail "SHA tidak valid" ;; esac
git rev-parse --verify "${sha}^{commit}" >/dev/null || fail "Commit tidak ditemukan: $sha"

epoch="${SOURCE_DATE_EPOCH:-$(git log -1 --format=%ct "$sha")}"
case "$epoch" in ''|*[!0-9]*) fail "SOURCE_DATE_EPOCH harus bilangan bulat detik" ;; esac

[ -d public/build ] && [ ! -L public/build ] || fail "public/build tidak ada atau berupa symlink; jalankan npm run build dulu"
[ -f public/build/manifest.json ] && [ ! -L public/build/manifest.json ] && [ -s public/build/manifest.json ] \
    || fail "public/build/manifest.json tidak ditemukan, berupa symlink, atau kosong"

# public/build: hanya berkas biasa dan direktori (tanpa symlink atau berkas khusus).
invalid="$(find public/build \( -type l -o \( ! -type f -a ! -type d \) \) -print -quit)"
if [ -n "$invalid" ]; then
    fail "public/build memuat symlink atau berkas khusus"
fi

[ -n "$out" ] || out="$(pwd)"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

mkdir -p "$work/tree"
git archive --format=tar "$sha" > "$work/git.tar"

# Tolak symlink/hardlink/berkas khusus bila suatu saat masuk ke pohon Git.
if ! "$TAR_BIN" -tvf "$work/git.tar" | awk '$1 !~ /^[-d]/ { bad=1 } END { exit bad }'; then
    fail "git archive memuat symlink, hardlink, atau berkas khusus"
fi

"$TAR_BIN" -xf "$work/git.tar" -C "$work/tree"
[ -d "$work/tree/public" ] && [ ! -L "$work/tree/public" ] || fail "Direktori public tidak ada di commit $sha"
[ ! -e "$work/tree/public/build" ] || fail "public/build tidak boleh sudah ter-track di commit $sha"

cp -R public/build "$work/tree/public/build"

# Normalisasi izin berkas agar konsisten lintas umask/OS.
find "$work/tree/public/build" -type d -exec chmod 755 {} +
find "$work/tree/public/build" -type f -exec chmod 644 {} +

# Daftar entri tingkat atas tanpa awalan './', urut alfabetis byte-wise (LC_ALL=C).
(cd "$work/tree" && find . -mindepth 1 -maxdepth 1 -printf '%P\0' | LC_ALL=C sort -z) > "$work/top.list"
[ -s "$work/top.list" ] || fail "Pohon rilis kosong"

# Susun SATU arsip GNU tar utuh dari staging (tanpa blok EOF nol di tengah arsip).
"$TAR_BIN" \
    --format=gnu \
    --sort=name \
    --mtime="@$epoch" \
    --owner=0 \
    --group=0 \
    --numeric-owner \
    --mode='u=rwX,go=rX' \
    -C "$work/tree" \
    --null -T "$work/top.list" \
    -cf "$work/$sha.tar"

# Paket luar: dua berkas, urutan tetap, owner 0/0, mtime tetap, mode 0644.
printf '%s  %s.tar\n' "$(sha256sum "$work/$sha.tar" | awk '{print $1}')" "$sha" > "$work/SHA256SUMS"
"$TAR_BIN" \
    --format=gnu \
    --sort=name \
    --mtime="@$epoch" \
    --owner=0 \
    --group=0 \
    --numeric-owner \
    --mode='0644' \
    -C "$work" \
    -cf "$work/release.tar" \
    SHA256SUMS "$sha.tar"

install -m 644 "$work/$sha.tar" "$out/$sha.tar"
install -m 644 "$work/SHA256SUMS" "$out/SHA256SUMS"
install -m 644 "$work/release.tar" "$out/release.tar"

printf 'SHA: %s\n' "$sha"
printf 'SOURCE_DATE_EPOCH: %s\n' "$epoch"
printf '%s\n' "$(sha256sum "$out/$sha.tar")"
printf '%s\n' "$(sha256sum "$out/release.tar")"
