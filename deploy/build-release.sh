#!/usr/bin/env bash
# Bangun paket rilis deterministik (SHA.tar, SHA256SUMS, release.tar) memakai GNU tar.
# Pemakaian: build-release.sh <commit-sha-40-hex> <direktori-public-build> <direktori-output>
set -Eeuo pipefail

export LC_ALL=C
export TZ=UTC

SHA="${1:?pakai: build-release.sh <commit-sha> <build-dir> <out-dir>}"
BUILD_DIR="${2:?pakai: build-release.sh <commit-sha> <build-dir> <out-dir>}"
OUT_DIR="${3:?pakai: build-release.sh <commit-sha> <build-dir> <out-dir>}"

fail() { printf 'GAGAL: %s\n' "$*" >&2; exit 1; }

[ "${#SHA}" -eq 40 ] || fail "SHA harus 40 karakter heksadesimal huruf kecil"
case "$SHA" in *[!0-9a-f]*) fail "SHA tidak valid" ;; esac
git rev-parse --verify "${SHA}^{commit}" >/dev/null || fail "Commit tidak ditemukan: $SHA"

EPOCH="$(git show -s --format=%ct "$SHA")"
case "$EPOCH" in
    ''|*[!0-9]*) fail "Timestamp commit tidak valid" ;;
esac

[ -d "$BUILD_DIR" ] && [ ! -L "$BUILD_DIR" ] || fail "Direktori build tidak valid: $BUILD_DIR"
[ -f "$BUILD_DIR/manifest.json" ] && [ ! -L "$BUILD_DIR/manifest.json" ] || fail "manifest.json tidak ditemukan di $BUILD_DIR"

# Pastikan build_dir tidak mengandung symlink atau berkas khusus.
if [ -n "$(find "$BUILD_DIR" \( -type l -o \( ! -type f -a ! -type d \) \) -print -quit)" ]; then
    fail "Direktori build mengandung symlink atau berkas khusus"
fi

TAR_BIN="${TAR_BIN:-tar}"
"$TAR_BIN" --version | grep -q 'GNU tar' || fail "Memerlukan GNU tar untuk arsip deterministik"

mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

mkdir -p "$STAGE/tree"
git archive --format=tar "$SHA" > "$STAGE/git.tar"

# Tolak symlink/berkas khusus bila suatu saat masuk ke pohon Git.
if "$TAR_BIN" -tvf "$STAGE/git.tar" | awk '$1 !~ /^[-d][rwxstST-]{9}$/ { found=1 } END { exit !found }'; then
    fail "git archive memuat symlink atau berkas khusus"
fi

"$TAR_BIN" -xf "$STAGE/git.tar" -C "$STAGE/tree"
[ -d "$STAGE/tree/public" ] || fail "Direktori public tidak ada di commit $SHA"
[ ! -e "$STAGE/tree/public/build" ] || fail "public/build tidak boleh sudah ter-track di commit $SHA"

cp -R "$BUILD_DIR" "$STAGE/tree/public/build"

# Normalisasi izin berkas agar konsisten lintas umask/OS.
find "$STAGE/tree/public/build" -type d -exec chmod 755 {} +
find "$STAGE/tree/public/build" -type f -exec chmod 644 {} +

# Daftar entri tingkat atas tanpa awalan './', urut alfabetis byte-wise (LC_ALL=C).
(cd "$STAGE/tree" && find . -mindepth 1 -maxdepth 1 -printf '%P\0' | sort -z) > "$STAGE/top.list"
[ -s "$STAGE/top.list" ] || fail "Pohon rilis kosong"

rm -f "$OUT_DIR/$SHA.tar" "$OUT_DIR/SHA256SUMS" "$OUT_DIR/release.tar"

"$TAR_BIN" \
    --format=gnu \
    --sort=name \
    --mtime="@$EPOCH" \
    --owner=0 \
    --group=0 \
    --numeric-owner \
    --mode='u=rwX,go=rX' \
    -C "$STAGE/tree" \
    --null -T "$STAGE/top.list" \
    -cf "$OUT_DIR/$SHA.tar"

chmod 644 "$OUT_DIR/$SHA.tar"
inner_hash="$(cd "$OUT_DIR" && sha256sum "$SHA.tar" | awk '{print $1}')"
printf '%s  %s\n' "$inner_hash" "$SHA.tar" > "$OUT_DIR/SHA256SUMS"
chmod 644 "$OUT_DIR/SHA256SUMS"

# Wrapper release.tar juga deterministik (format, urutan, mtime, owner, mode tetap).
"$TAR_BIN" \
    --format=gnu \
    --sort=name \
    --mtime="@$EPOCH" \
    --owner=0 \
    --group=0 \
    --numeric-owner \
    --mode='0644' \
    -C "$OUT_DIR" \
    -cf "$OUT_DIR/release.tar" \
    SHA256SUMS "$SHA.tar"

chmod 644 "$OUT_DIR/release.tar"
printf '%s\n' "$SHA"
