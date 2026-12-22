#!/usr/bin/env bash
# Uji terpadu skrip deploy SakuStok tanpa server dan tanpa kredensial.
#
#   bash deploy/test-release.sh
#
# 1. Determinisme & ekstraksi nyata: menjalankan deploy/build-release.sh (builder yang
#    sama dengan workflow produksi) dua kali dengan mtime, izin, dan urutan build berbeda;
#    memastikan tidak ada blok EOF nol di tengah arsip, public/build/manifest.json dan
#    seluruh aset terekstrak tanpa `tar -i`, owner/group 0/0, mtime commit/SOURCE_DATE_EPOCH,
#    serta izin artisan 0755.
# 2. Keamanan validator fail-closed (Bagian 2): kasus negatif + kasus positif valid.
# 3. CI gate & fingerprint (Bagian 2B): unit test check-ci-runs.py (termasuk pagination >100 run)
#    dan verify-host-fingerprint.sh (sumber validasi tunggal).
# 4. Keamanan authorize-deploy.sh (Bagian 2C, Linux/CI): SR-2 I/O/key preservation & SR-3 NUL/LF/CR.
# 5. Integrasi release-command.sh (Bagian 3, Linux/CI): argumen CLI, envelope, traversal,
#    symlink, .env, checksum, paket sah, rerun identik, FD lock + parent flock (SR-5),
#    dan uji mandiri konflik arsip berbeda old_sum/new_sum (SR-6).
#
# Memerlukan: bash, git, GNU tar, sha256sum, base64, awk, grep, python3/python, dan php
# (opsional untuk integrasi paket sah/rerun).
set -Eeuo pipefail

# Di runner Ubuntu kedua bagian POSIX harus berjalan lengkap tanpa skip.
if [ "${GITHUB_ACTIONS:-}" = true ]; then
    [ "$(uname -s)" = Linux ] && [ "$(id -u)" -ne 0 ] && [ -x /usr/bin/flock ] \
        || { echo "GAGAL: Bagian 2C dan 3 memerlukan Linux non-root dengan flock" >&2; exit 1; }
    command -v php >/dev/null
    command -v ssh-keygen >/dev/null
fi

export LC_ALL=C
export TZ=UTC

repo="$(cd "$(dirname "$0")/.." && pwd)"
cd "$repo"
build_script="$repo/deploy/build-release.sh"
validate_script="$repo/deploy/validate-archive.sh"
command_script="$repo/deploy/release-command.sh"
sha="$(git rev-parse HEAD)"
epoch="$(git log -1 --format=%ct "$sha")"

PYTHON_BIN="${PYTHON_BIN:-}"
if [ -z "$PYTHON_BIN" ]; then
    for cand in python3 python; do
        if command -v "$cand" >/dev/null 2>&1 && "$cand" -c "import sys" >/dev/null 2>&1; then
            PYTHON_BIN="$cand"
            break
        fi
    done
    if [ -z "$PYTHON_BIN" ]; then
        echo "GAGAL: python3/python yang dapat dijalankan diperlukan untuk verifikasi blok tar dan arsip uji sintetis" >&2
        exit 1
    fi
fi

tar --version | grep -q 'GNU tar' || { echo "GAGAL: memerlukan GNU tar" >&2; exit 1; }

work="$(mktemp -d)"
mtimes_saved=0
restore_build_meta() {
    if [ "$mtimes_saved" -eq 1 ] && [ -f "$work/mtimes" ]; then
        while IFS= read -r -d '' line; do
            touch -d "@${line%% *}" "${line#* }" 2>/dev/null || true
        done < "$work/mtimes"
    fi
    rm -rf "$work"
}
trap restore_build_meta EXIT

failures=0
pass() { printf '  ok   %s\n' "$*"; }
bad() { printf '  GAGAL %s\n' "$*" >&2; failures=$((failures + 1)); }
sha_of() { sha256sum "$1" | awk '{print $1}'; }

# --- 1. Determinisme & ekstraksi nyata builder produksi -------------------------
printf 'Determinisme dan keutuhan arsip rilis\n'
[ -d public/build ] && [ ! -L public/build ] || { echo "public/build tidak ada atau berupa symlink; jalankan npm run build dulu" >&2; exit 1; }
[ -f public/build/manifest.json ] && [ ! -L public/build/manifest.json ] || { echo "public/build/manifest.json tidak ditemukan" >&2; exit 1; }

find public/build -printf '%T@ %p\0' > "$work/mtimes"
mtimes_saved=1

"$build_script" --out "$work/first" >/dev/null

# Ubah mtime seluruh berkas build agar build kedua terbukti tidak bergantung timestamp.
find public/build -exec touch -d '2001-02-03 04:05:06 UTC' {} +
"$build_script" --out "$work/second" >/dev/null

# Pulihkan mtime asli segera setelah build kedua.
while IFS= read -r -d '' line; do
    touch -d "@${line%% *}" "${line#* }" 2>/dev/null || true
done < "$work/mtimes"
mtimes_saved=0

inner1="$(sha_of "$work/first/$sha.tar")"
inner2="$(sha_of "$work/second/$sha.tar")"
wrap1="$(sha_of "$work/first/release.tar")"
wrap2="$(sha_of "$work/second/release.tar")"

[ "$inner1" = "$inner2" ] \
    && pass "dua build memberi $sha.tar identik: $inner1" \
    || bad "$sha.tar berbeda antar build: $inner1 vs $inner2"
[ "$wrap1" = "$wrap2" ] \
    && pass "dua build memberi release.tar identik: $wrap1" \
    || bad "release.tar berbeda antar build: $wrap1 vs $wrap2"
[ "$(cat "$work/first/SHA256SUMS")" = "$(cat "$work/second/SHA256SUMS")" ] \
    && pass "SHA256SUMS identik" \
    || bad "SHA256SUMS berbeda"

# Uji SOURCE_DATE_EPOCH override.
override_epoch="1700000000"
SOURCE_DATE_EPOCH="$override_epoch" "$build_script" --out "$work/epoch" >/dev/null
expected_override_date="$(date -u -d "@$override_epoch" '+%Y-%m-%d %H:%M')"
tar -tvf "$work/epoch/$sha.tar" > "$work/epoch_list.txt"
if awk -v d="$expected_override_date" '$4 " " $5 != d { found=1 } END { exit !found }' "$work/epoch_list.txt"; then
    bad "SOURCE_DATE_EPOCH tidak diterapkan merata (harapan $expected_override_date)"
else
    pass "SOURCE_DATE_EPOCH ($override_epoch -> $expected_override_date UTC) diterapkan pada seluruh entri"
fi

# Uji urutan pembuatan terbalik & normalisasi izin di repo sementara (tanpa mengubah izin repo asli).
mkdir -p "$work/order-repo/deploy" "$work/order-repo/public" "$work/order-out1" "$work/order-out2"
cp "$build_script" "$work/order-repo/deploy/build-release.sh"
chmod +x "$work/order-repo/deploy/build-release.sh"
printf 'ok\n' > "$work/order-repo/public/index.php"
printf '#!/usr/bin/env php\n<?php\n' > "$work/order-repo/artisan"
chmod 755 "$work/order-repo/artisan"
git -C "$work/order-repo" init -q
git -C "$work/order-repo" config core.autocrlf false
git -C "$work/order-repo" config user.name "Test"
git -C "$work/order-repo" config user.email "test@example.test"
git -C "$work/order-repo" add deploy/build-release.sh public/index.php artisan
git -C "$work/order-repo" commit -q -m "order-test"
order_sha="$(git -C "$work/order-repo" rev-parse HEAD)"

mkdir -p "$work/order-repo/public/build/assets"
printf '{"a":{"file":"assets/a-first.js"}}\n' > "$work/order-repo/public/build/manifest.json"
printf 'first\n' > "$work/order-repo/public/build/assets/a-first.js"
printf 'mid\n' > "$work/order-repo/public/build/assets/m-mid.css"
printf 'last\n' > "$work/order-repo/public/build/assets/z-last.js"
find "$work/order-repo/public/build" -exec touch -d '2025-01-01 00:00:00 UTC' {} +
"$work/order-repo/deploy/build-release.sh" --out "$work/order-out1" >/dev/null

rm -rf "$work/order-repo/public/build"
mkdir -p "$work/order-repo/public/build/assets"
printf 'last\n' > "$work/order-repo/public/build/assets/z-last.js"
printf 'mid\n' > "$work/order-repo/public/build/assets/m-mid.css"
printf 'first\n' > "$work/order-repo/public/build/assets/a-first.js"
printf '{"a":{"file":"assets/a-first.js"}}\n' > "$work/order-repo/public/build/manifest.json"
find "$work/order-repo/public/build" -exec touch -d '2027-06-15 12:34:56 UTC' {} +
chmod 666 "$work/order-repo/public/build/manifest.json" || true
"$work/order-repo/deploy/build-release.sh" --out "$work/order-out2" >/dev/null

[ "$(sha_of "$work/order-out1/$order_sha.tar")" = "$(sha_of "$work/order-out2/$order_sha.tar")" ] \
    && [ "$(sha_of "$work/order-out1/release.tar")" = "$(sha_of "$work/order-out2/release.tar")" ] \
    && pass "urutan pembuatan terbalik & chmod berbeda menghasilkan arsip identik" \
    || bad "urutan pembuatan terbalik/izin berbeda menghasilkan arsip berbeda"

# Ekstraksi nyata TANPA `tar -i` dan pemeriksaan seluruh aset public/build.
printf 'Ekstraksi paket rilis\n'
mkdir "$work/package" "$work/installed"
tar -xf "$work/first/release.tar" -C "$work/package"
(cd "$work/package" && sha256sum -c SHA256SUMS)
tar -tf "$work/package/$sha.tar" > "$work/entries.txt"
tar -xf "$work/package/$sha.tar" -C "$work/installed"
for file in artisan bootstrap/app.php public/index.php; do
    git show "$sha:$file" | cmp - "$work/installed/$file"
done
pass "berkas aplikasi hasil ekstraksi sama dengan commit"

"$PYTHON_BIN" - "$work/entries.txt" "$work/installed" <<'PY'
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
        if not path.is_relative_to(root) or ".." in path.parts or not (installed / path).is_file() or not (installed / path).stat().st_size:
            sys.exit(f"GAGAL: referensi manifest tidak valid: {name}")
print("  ok   satu manifest, CSS, JS dan seluruh aset Vite identik setelah ekstraksi standar")
PY

[ -f "$work/installed/public/build/manifest.json" ] && [ -s "$work/installed/public/build/manifest.json" ] \
    && pass "ekstraksi normal (tanpa -i) memuat public/build/manifest.json" \
    || bad "public/build/manifest.json hilang saat ekstraksi normal (tanpa -i)"

missing_assets=0
while IFS= read -r -d '' rel; do
    if [ ! -f "$work/installed/public/build/$rel" ] || ! cmp -s "public/build/$rel" "$work/installed/public/build/$rel"; then
        missing_assets=$((missing_assets + 1))
        bad "aset public/build/$rel hilang atau berbeda setelah ekstraksi"
    fi
done < <(cd public/build && find . -type f -printf '%P\0')
[ "$missing_assets" -eq 0 ] && pass "seluruh aset public/build terekstrak utuh tanpa -i"

# Pastikan tidak ada blok EOF nol di tengah arsip inner (validasi struktur tar murni).
PY_INNER="$work/first/$sha.tar"
if command -v cygpath >/dev/null 2>&1; then
    PY_INNER="$(cygpath -w "$PY_INNER")"
fi
if "$PYTHON_BIN" - "$PY_INNER" <<'PY'
import sys, tarfile
data = open(sys.argv[1], "rb").read()
off = 0
saw_eof = False
while off + 512 <= len(data):
    blk = data[off:off+512]
    if blk == b"\0" * 512:
        saw_eof = True
        off += 512
        continue
    if saw_eof:
        raise SystemExit(f"Ditemukan data tar setelah blok EOF nol pada offset {off}")
    size = int(blk[124:136].strip(b"\0 ") or b"0", 8)
    off += 512 + ((size + 511) // 512) * 512
with tarfile.open(sys.argv[1], "r:") as tf:
    names = tf.getnames()
if "public/build/manifest.json" not in names:
    raise SystemExit("public/build/manifest.json tidak terbaca oleh tarfile standar")
PY
then
    pass "tidak ada blok EOF nol di tengah $sha.tar (dibaca konsisten oleh tar standar)"
else
    bad "$sha.tar memiliki blok EOF nol di tengah arsip atau manifest tidak terbaca"
fi

# Metadata: owner/group 0/0, mtime commit, mode artisan 0755, file valid lengkap.
tar -tvf "$work/first/$sha.tar" > "$work/list1.txt"
tar -tvf "$work/first/release.tar" > "$work/wrap_list.txt"
tar -tf "$work/first/$sha.tar" > "$work/paths1.txt"

if awk '$2 != "0/0" { found=1 } END { exit !found }' "$work/list1.txt" || awk '$2 != "0/0" { found=1 } END { exit !found }' "$work/wrap_list.txt"; then
    bad "ditemukan owner/group selain 0/0 pada arsip"
else
    pass "owner/group 0/0 pada seluruh entri inner dan wrapper"
fi

expected_date="$(date -u -d "@$epoch" '+%Y-%m-%d %H:%M')"
if awk -v d="$expected_date" '$4 " " $5 != d { found=1 } END { exit !found }' "$work/list1.txt"; then
    bad "ada entri dengan timestamp berbeda dari commit ($expected_date UTC)"
else
    pass "timestamp seluruh entri memakai mtime commit ($expected_date UTC)"
fi

artisan_mode="$(awk '$6 == "artisan" { print $1 }' "$work/list1.txt")"
[ "$artisan_mode" = "-rwxr-xr-x" ] \
    && pass "izin executable artisan tetap $artisan_mode" \
    || bad "izin executable artisan berubah: ${artisan_mode:-missing}"

req_ok=1
for required in ".env.example" "bootstrap/cache/.gitignore" "storage/app/public/.gitignore" "storage/framework/cache/data/.gitignore" "public/build/manifest.json" "artisan"; do
    if ! grep -Fxq "$required" "$work/paths1.txt"; then
        bad "berkas valid hilang dari arsip: $required"
        req_ok=0
    fi
done
[ "$req_ok" -eq 1 ] && pass "seluruh berkas valid wajib tersedia di dalam arsip"

# Validasi paket rilis nyata menggunakan validate-archive.sh (bebas file sensitif).
verified="$(bash "$validate_script" "$work/first/release.tar" "$work/valid_work")"
[ "$verified" = "$sha" ] \
    && pass "arsip nyata build-release.sh lolos validate-archive.sh ($verified)" \
    || bad "SHA terverifikasi tidak cocok: $verified"

# --- 2. Keamanan validator (kasus negatif fail-closed) -----------------------
printf 'Keamanan validate-archive.sh (fail-closed)\n'
PY_WORK="$work"
if command -v cygpath >/dev/null 2>&1; then
    PY_WORK="$(cygpath -w "$work")"
fi
if "$PYTHON_BIN" - "$PY_WORK" "$sha" "$validate_script" <<'PY'
import hashlib, io, os, subprocess, sys, tarfile

tmp, sha, validator = sys.argv[1], sys.argv[2], sys.argv[3]
bash_bin = os.environ.get("BASH_BIN", "bash")

def make_envelope(inner_path, out_pkg, archive_name=None, extra_files=None, sums_override=None, envelope_mode="normal", file_mode=0o644, trailing_data=None):
    name = archive_name or f"{sha}.tar"
    with open(inner_path, "rb") as f:
        data = f.read()
    digest = hashlib.sha256(data).hexdigest()
    sums = (sums_override if sums_override is not None else f"{digest}  {name}\n").encode("utf-8")
    with tarfile.open(out_pkg, "w", format=tarfile.GNU_FORMAT) as tf:
        if envelope_mode == "symlink":
            ti = tarfile.TarInfo(name="SHA256SUMS")
            ti.type = tarfile.SYMTYPE
            ti.linkname = "/etc/passwd"
            tf.addfile(ti)
        else:
            ti = tarfile.TarInfo(name="SHA256SUMS")
            ti.size = len(sums)
            ti.mode = file_mode
            tf.addfile(ti, io.BytesIO(sums))
        if envelope_mode != "one_file":
            ti2 = tarfile.TarInfo(name=name)
            ti2.size = len(data)
            ti2.mode = file_mode
            tf.addfile(ti2, io.BytesIO(data))
        if envelope_mode == "dir":
            td = tarfile.TarInfo(name="extra/")
            td.type = tarfile.DIRTYPE
            td.mode = 0o755
            tf.addfile(td)
        if extra_files:
            for ename, ebytes in extra_files.items():
                tx = tarfile.TarInfo(name=ename)
                tx.size = len(ebytes)
                tx.mode = 0o644
                tf.addfile(tx, io.BytesIO(ebytes))
    if trailing_data:
        with open(out_pkg, "ab") as f:
            f.write(trailing_data)

def make_inner(path, entries, trailing_data=None):
    with tarfile.open(path, "w", format=tarfile.GNU_FORMAT) as tf:
        base = tarfile.TarInfo(name="README.md")
        base_data = b"ok\n"
        base.size = len(base_data)
        base.mode = 0o644
        tf.addfile(base, io.BytesIO(base_data))
        for item in entries:
            kind = item[0]
            name = item[1]
            ti = tarfile.TarInfo(name=name)
            ti.uid = 0
            ti.gid = 0
            if kind == "file":
                payload = item[2] if len(item) > 2 else b"x"
                mode = item[3] if len(item) > 3 else 0o644
                ti.size = len(payload)
                ti.mode = mode
                tf.addfile(ti, io.BytesIO(payload))
            elif kind == "dir":
                ti.type = tarfile.DIRTYPE
                ti.mode = item[2] if len(item) > 2 else 0o755
                tf.addfile(ti)
            elif kind == "symlink":
                ti.type = tarfile.SYMTYPE
                ti.linkname = item[2]
                ti.mode = 0o777
                tf.addfile(ti)
            elif kind == "hardlink":
                ti.type = tarfile.LNKTYPE
                ti.linkname = item[2]
                ti.mode = 0o644
                tf.addfile(ti)
            elif kind == "fifo":
                ti.type = tarfile.FIFOTYPE
                ti.mode = 0o644
                tf.addfile(ti)
            elif kind == "char":
                ti.type = tarfile.CHRTYPE
                ti.mode = 0o600
                ti.devmajor = 1
                ti.devminor = 3
                tf.addfile(ti)
            elif kind == "block":
                ti.type = tarfile.BLKTYPE
                ti.mode = 0o600
                ti.devmajor = 8
                ti.devminor = 0
                tf.addfile(ti)
    if trailing_data:
        with open(path, "ab") as f:
            f.write(trailing_data)

total_neg = 0

def expect_reject(label, pkg, work_dir, expected_substr=None):
    global total_neg
    total_neg += 1
    res = subprocess.run([bash_bin, validator, os.path.basename(pkg), os.path.basename(work_dir)], cwd=tmp, capture_output=True, text=True)
    if res.returncode == 0:
        raise AssertionError(f"SEHARUSNYA DITOLAK tetapi lolos: {label}")
    if "Ditolak:" not in res.stderr:
        raise AssertionError(f"Pesan penolakan tidak sesuai untuk {label}: rc={res.returncode} stderr={res.stderr!r}")
    if expected_substr and expected_substr not in res.stderr:
        raise AssertionError(f"Alasan penolakan tidak sesuai untuk {label}: harapkan {expected_substr!r}, dapat {res.stderr!r}")

def expect_accept(label, pkg, work_dir):
    res = subprocess.run([bash_bin, validator, os.path.basename(pkg), os.path.basename(work_dir)], cwd=tmp, capture_output=True, text=True)
    if res.returncode != 0 or res.stdout.strip() != sha:
        raise AssertionError(f"SEHARUSNYA DITERIMA tetapi gagal: {label}: rc={res.returncode} out={res.stdout!r} err={res.stderr!r}")

good_inner = os.path.join(tmp, "good.tar")
good_pkg = os.path.join(tmp, "good_pkg.tar")
make_inner(good_inner, [
    ("file", ".env.example"),
    ("file", ".editorconfig"),
    ("file", ".htaccess"),
    ("file", "public/.htaccess"),
    ("file", "config/env.php"),
    ("file", "artisan", b"#!/usr/bin/env php\n", 0o755),
    ("file", "app/Models/User.php"),
    ("dir", "bootstrap/cache/"),
    ("file", "bootstrap/cache/.gitignore"),
    ("dir", "storage/"),
    ("dir", "storage/app/"),
    ("file", "storage/app/.gitignore"),
    ("dir", "storage/app/public/"),
    ("file", "storage/app/public/.gitignore"),
    ("dir", "storage/framework/cache/data/"),
    ("file", "storage/framework/cache/data/.gitignore"),
    ("file", "storage/logs/.gitignore"),
    ("file", "public/build/manifest.json"),
    ("file", "public/build/assets/app.js"),
])
make_envelope(good_inner, good_pkg)
expect_accept("valid_repo_files", good_pkg, os.path.join(tmp, "w_good"))

# Kasus isi arsip berbahaya (termasuk remediasi M-2, M-4, L-1, L-2).
bad_cases = [
    ("abs_etc_passwd", [("file", "/etc/passwd")]),
    ("abs_app_file", [("file", "/app/index.php")]),
    ("dotdot_bare", [("file", "..")]),
    ("dotdot_prefix", [("file", "../evil.php")]),
    ("dotdot_middle", [("file", "app/../evil.php")]),
    ("dotdot_end", [("dir", "app/..")]),
    ("leading_dot_slash", [("file", "./composer.json")]),
    ("inner_dot_slash", [("file", "app/./index.php")]),
    ("trailing_dot_segment", [("dir", "app/.")]),
    ("leading_dash_file", [("file", "-rf")]),
    ("leading_dash_nested", [("file", "app/-evil.php")]),
    ("double_slash", [("file", "app//index.php")]),
    ("backslash", [("file", "app\\evil.php")]),
    ("newline_in_name", [("file", "app/evil\nname.php")]),
    ("carriage_return_in_name", [("file", "app/evil\rname.php")]),
    ("duplicate_entry", [("file", "app/dup.php"), ("file", "app/dup.php")]),
    ("symlink", [("symlink", "public/evil", "/etc/passwd")]),
    ("hardlink", [("hardlink", "evil.md", "README.md")]),
    ("fifo", [("fifo", "runtime.pipe")]),
    ("char_device", [("char", "dev_null")]),
    ("block_device", [("block", "dev_sda")]),
    ("perm_setuid", [("file", "public/s.php", b"x", 0o4755)]),
    ("perm_setgid", [("file", "public/sg.php", b"x", 0o2755)]),
    ("perm_sticky", [("file", "public/st.php", b"x", 0o1755)]),
    ("perm_world_writable_0777", [("file", "public/ww.php", b"x", 0o777)]),
    ("perm_world_writable_0666", [("file", "public/ww2.php", b"x", 0o666)]),
    ("perm_group_writable_0664", [("file", "public/gw.php", b"x", 0o664)]),
    ("perm_group_writable_dir_0775", [("dir", "public/gwdir/", 0o775)]),
    ("env_root", [("file", ".env")]),
    ("env_local", [("file", ".env.local")]),
    ("env_production", [("file", ".env.production")]),
    ("env_subdir", [("file", "config/.env")]),
    ("env_example_subdir", [("file", "config/.env.example")]),
    ("env_example_dir", [("dir", ".env.example/")]),
    ("env_backup", [("file", ".env_backup")]),
    ("env_dash_production", [("file", ".env-production")]),
    ("env2", [("file", ".env2")]),
    ("prod_env", [("file", "prod.env")]),
    ("backup_env", [("file", "backup.env")]),
    ("envrc", [("file", ".envrc")]),
    ("config_prod_env_backup", [("file", "config/prod.env.backup")]),
    ("config_dot_env_prod_bak", [("file", "config/.env.production.bak")]),
    ("database_dot_env_old", [("file", "database/.env.old")]),
    ("staging_env_save", [("file", "staging.env.save")]),
    ("bootstrap_gitignore_dir", [("dir", "bootstrap/cache/.gitignore/")]),
    ("bootstrap_gitkeep_dir", [("dir", "bootstrap/cache/.gitkeep/")]),
    ("storage_gitignore_dir", [("dir", "storage/app/.gitignore/")]),
    ("storage_gitkeep_dir", [("dir", "storage/logs/.gitkeep/")]),
    ("private_key_pem", [("file", "certs/server.pem")]),
    ("private_key_key", [("file", "keys/app.key")]),
    ("private_key_p12", [("file", "keys/store.p12")]),
    ("private_key_pfx", [("file", "keys/store.pfx")]),
    ("ssh_id_rsa", [("file", "id_rsa")]),
    ("ssh_id_ed25519", [("file", "sub/id_ed25519")]),
    ("authorized_keys", [("file", "authorized_keys")]),
    ("auth_json", [("file", "auth.json")]),
    ("credentials_json", [("file", "credentials.json")]),
    ("netrc", [("file", ".netrc")]),
    ("htpasswd", [("file", ".htpasswd")]),
    ("sql_dump", [("file", "backup.sql")]),
    ("sql_gz_dump", [("file", "dump.sql.gz")]),
    ("sqlite_db", [("file", "database/database.sqlite")]),
    ("sqlite_wal", [("file", "database/database.sqlite-wal")]),
    ("sqlite_shm", [("file", "database/database.sqlite-shm")]),
    ("sqlite3_db", [("file", "app.sqlite3")]),
    ("raw_db", [("file", "data.db")]),
    ("dump_file", [("file", "prod.dump")]),
    ("log_file", [("file", "app.log")]),
    ("editor_tilde_backup", [("file", "config/app.php~")]),
    ("bootstrap_config_cache", [("file", "bootstrap/cache/config.php")]),
    ("bootstrap_packages_cache", [("file", "bootstrap/cache/packages.php")]),
    ("storage_laravel_log", [("file", "storage/logs/laravel.log")]),
    ("storage_deployed_sha", [("file", "storage/app/deployed-sha.txt")]),
    ("storage_private_file", [("file", "storage/app/private/secret.txt")]),
    ("storage_session_file", [("file", "storage/framework/sessions/abc123")]),
    ("storage_unknown_dir", [("file", "storage/other/file.txt")]),
    ("public_hot", [("file", "public/hot")]),
    ("public_storage", [("file", "public/storage/file.txt")]),
    ("public_build_php", [("file", "public/build/shell.php")]),
    ("public_build_map", [("file", "public/build/assets/app.js.map")]),
    ("git_dir", [("file", ".git/config")]),
    ("vendor_dir", [("file", "vendor/autoload.php")]),
    ("node_modules_dir", [("file", "node_modules/pkg/index.js")]),
    ("backups_dir", [("file", "sakustok-backups/pre-deploy.sql")]),
]

for idx, (label, entries) in enumerate(bad_cases):
    inner = os.path.join(tmp, f"bad_{idx}.tar")
    pkg = os.path.join(tmp, f"bad_pkg_{label}.tar")
    make_inner(inner, entries)
    make_envelope(inner, pkg)
    expect_reject(label, pkg, os.path.join(tmp, f"w_bad_{idx}"))

# 10 kasus envelope rusak, checksum salah, nama SHA salah, arsip kosong, >100 MB.
empty_inner = os.path.join(tmp, "empty.tar")
with tarfile.open(empty_inner, "w", format=tarfile.GNU_FORMAT):
    pass
empty_pkg = os.path.join(tmp, "empty_pkg.tar")
make_envelope(empty_inner, empty_pkg)
expect_reject("empty_inner_archive", empty_pkg, os.path.join(tmp, "w_empty"))

env_one = os.path.join(tmp, "env_one.tar")
make_envelope(good_inner, env_one, envelope_mode="one_file")
expect_reject("envelope_one_file", env_one, os.path.join(tmp, "w_one"))

env_three = os.path.join(tmp, "env_three.tar")
make_envelope(good_inner, env_three, extra_files={"extra.txt": b"nope"})
expect_reject("envelope_three_files", env_three, os.path.join(tmp, "w_three"))

env_dir = os.path.join(tmp, "env_dir.tar")
make_envelope(good_inner, env_dir, envelope_mode="dir")
expect_reject("envelope_with_dir", env_dir, os.path.join(tmp, "w_dir"))

env_sym = os.path.join(tmp, "env_sym.tar")
make_envelope(good_inner, env_sym, envelope_mode="symlink")
expect_reject("envelope_with_symlink", env_sym, os.path.join(tmp, "w_sym"))

bad_sha = os.path.join(tmp, "bad_sha.tar")
make_envelope(good_inner, bad_sha, archive_name="ABCDEF.tar")
expect_reject("envelope_bad_sha", bad_sha, os.path.join(tmp, "w_bsha"))

bad_sums_lines = os.path.join(tmp, "bad_sums_lines.tar")
digest = hashlib.sha256(open(good_inner, "rb").read()).hexdigest()
make_envelope(good_inner, bad_sums_lines, sums_override=f"{digest}  {sha}.tar\n{digest}  {sha}.tar\n")
expect_reject("checksum_two_lines", bad_sums_lines, os.path.join(tmp, "w_slines"))

bad_sums_hash = os.path.join(tmp, "bad_sums_hash.tar")
make_envelope(good_inner, bad_sums_hash, sums_override=f"{'0'*64}  {sha}.tar\n")
expect_reject("checksum_mismatch", bad_sums_hash, os.path.join(tmp, "w_smis"))

bad_sums_file = os.path.join(tmp, "bad_sums_file.tar")
make_envelope(good_inner, bad_sums_file, sums_override=f"{digest}  other.tar\n")
expect_reject("checksum_wrong_filename", bad_sums_file, os.path.join(tmp, "w_sfile"))

oversize = os.path.join(tmp, "oversize.tar")
with open(oversize, "wb") as f:
    f.truncate(104857601)
expect_reject("oversize_over_100mb", oversize, os.path.join(tmp, "w_over"))

# Remediasi M-2 (izin envelope) & M-3 (data tersembunyi/sampah setelah EOF nol).
env_exec = os.path.join(tmp, "env_exec.tar")
make_envelope(good_inner, env_exec, file_mode=0o755)
expect_reject("envelope_executable_mode", env_exec, os.path.join(tmp, "w_eexec"), "izin berkas")

env_suid = os.path.join(tmp, "env_suid.tar")
make_envelope(good_inner, env_suid, file_mode=0o4644)
expect_reject("envelope_setuid_mode", env_suid, os.path.join(tmp, "w_esuid"), "izin berkas")

env_ww = os.path.join(tmp, "env_ww.tar")
make_envelope(good_inner, env_ww, file_mode=0o666)
expect_reject("envelope_world_writable_mode", env_ww, os.path.join(tmp, "w_eww"), "izin berkas")

evil_tail_buf = io.BytesIO()
with tarfile.open(fileobj=evil_tail_buf, mode="w", format=tarfile.GNU_FORMAT) as tf:
    ti = tarfile.TarInfo(".env")
    ti.size = 6
    ti.mode = 0o644
    tf.addfile(ti, io.BytesIO(b"EVIL=1"))
evil_tail = evil_tail_buf.getvalue()

hidden_inner = os.path.join(tmp, "hidden_inner.tar")
make_inner(hidden_inner, [("file", "ok.txt")], trailing_data=evil_tail)
hidden_inner_pkg = os.path.join(tmp, "hidden_inner_pkg.tar")
make_envelope(hidden_inner, hidden_inner_pkg)
expect_reject("hidden_archive_after_eof_inner", hidden_inner_pkg, os.path.join(tmp, "w_hinner"), "EOF")

garbage_inner = os.path.join(tmp, "garbage_inner.tar")
make_inner(garbage_inner, [("file", "ok.txt")], trailing_data=b"X" * 1024)
garbage_inner_pkg = os.path.join(tmp, "garbage_inner_pkg.tar")
make_envelope(garbage_inner, garbage_inner_pkg)
expect_reject("trailing_garbage_after_eof_inner", garbage_inner_pkg, os.path.join(tmp, "w_ginner"), "EOF")

hidden_env_pkg = os.path.join(tmp, "hidden_env_pkg.tar")
make_envelope(good_inner, hidden_env_pkg, trailing_data=evil_tail)
expect_reject("hidden_archive_after_eof_envelope", hidden_env_pkg, os.path.join(tmp, "w_henv"), "EOF")

garbage_env_pkg = os.path.join(tmp, "garbage_env_pkg.tar")
make_envelope(good_inner, garbage_env_pkg, trailing_data=b"Z" * 1024)
expect_reject("trailing_garbage_after_eof_envelope", garbage_env_pkg, os.path.join(tmp, "w_genv"), "EOF")

trunc_inner = os.path.join(tmp, "trunc_inner.tar")
make_inner(trunc_inner, [("file", "ok.txt")])
with open(trunc_inner, "rb") as f:
    raw = f.read()
while raw.endswith(b"\0" * 512):
    raw = raw[:-512]
raw += b"\0" * 512  # hanya 1 blok nol (kurang dari standar 2 blok EOF)
with open(trunc_inner, "wb") as f:
    f.write(raw)
trunc_pkg = os.path.join(tmp, "trunc_pkg.tar")
make_envelope(trunc_inner, trunc_pkg)
expect_reject("truncated_eof_marker", trunc_pkg, os.path.join(tmp, "w_trunc"), "EOF")

print(f"  ok   seluruh {total_neg} kasus negatif & envelope/EOF/izin rusak ditolak")
PY
then
    :
else
    bad "satu atau lebih kasus validator fail-closed gagal"
fi

# --- 2B. Unit test CI gate (H-1/M-6/SR-1) + verify-host-fingerprint.sh (L-3/SR-7/SR-9) ---
printf 'CI gate (check-ci-runs.py) dan verify-host-fingerprint.sh\n'
if "$PYTHON_BIN" - "$repo/deploy/check-ci-runs.py" <<'PY'
import json, subprocess, sys

script = sys.argv[1]
sha = "a" * 40
other_sha = "b" * 40

ci_count = 0

def run(name, payload, exp_sha, exp_ref, event, want_rc, want_substr=None):
    global ci_count
    ci_count += 1
    res = subprocess.run([sys.executable, script, exp_sha, exp_ref, event], input=json.dumps(payload), text=True, capture_output=True)
    if res.returncode != want_rc:
        raise AssertionError(f"{name}: rc={res.returncode} != {want_rc} | out={res.stdout!r} err={res.stderr!r}")
    if want_substr and want_substr not in (res.stdout + res.stderr):
        raise AssertionError(f"{name}: harapkan {want_substr!r} | out={res.stdout!r} err={res.stderr!r}")

def mk(name, run_id, attempt=1, status="completed", conclusion="success", head_sha=sha, branch="main", event="push"):
    return {"id": run_id, "name": name, "run_attempt": attempt, "status": status, "conclusion": conclusion, "head_sha": head_sha, "head_branch": branch, "event": event}

both_ok = {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10), mk("Audit saldo", 11)]}
run("workflow_run_both_ok", both_ok, sha, "refs/heads/main", "workflow_run", 0)
run("workflow_dispatch_both_ok", both_ok, sha, "refs/heads/main", "workflow_dispatch", 0)
run("workflow_dispatch_non_main_ref", both_ok, sha, "refs/heads/feat/x", "workflow_dispatch", 1, "refs/heads/main")
run("wrong_event_pull_request", {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10, event="pull_request"), mk("Audit saldo", 11)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "belum ditemukan")
run("wrong_branch", {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10, branch="feat/x"), mk("Audit saldo", 11)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "belum ditemukan")
run("wrong_sha", {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10, head_sha=other_sha), mk("Audit saldo", 11)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "belum ditemukan")
run("dispatch_missing_ci", {"total_count": 1, "workflow_runs": [mk("Tes SakuStok", 10)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "belum ditemukan")
run("workflow_run_missing_waits", {"total_count": 1, "workflow_runs": [mk("Tes SakuStok", 10)]}, sha, "refs/heads/main", "workflow_run", 2, "Menunggu")
run("dispatch_in_progress_fails", {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10), mk("Audit saldo", 11, status="in_progress", conclusion=None)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "in_progress")
run("workflow_run_in_progress_waits", {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10), mk("Audit saldo", 11, status="in_progress", conclusion=None)]}, sha, "refs/heads/main", "workflow_run", 2, "Menunggu")
run("cancelled_fails", {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10), mk("Audit saldo", 11, conclusion="cancelled")]}, sha, "refs/heads/main", "workflow_run", 1, "cancelled")
run("failed_fails", {"total_count": 2, "workflow_runs": [mk("Tes SakuStok", 10, conclusion="failure"), mk("Audit saldo", 11)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "failure")
# M-6: dua run terpisah dengan run_attempt=1; id terbaru gagal -> WAJIB DITOLAK!
run("m6_latest_id_failed", {"total_count": 3, "workflow_runs": [mk("Tes SakuStok", 20, 1, conclusion="success"), mk("Tes SakuStok", 25, 1, conclusion="failure"), mk("Audit saldo", 21)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "failure")
# M-6: dua run terpisah dengan run_attempt=1; id terbaru sukses -> LOLOS!
run("m6_latest_id_success", {"total_count": 3, "workflow_runs": [mk("Tes SakuStok", 20, 1, conclusion="failure"), mk("Tes SakuStok", 25, 1, conclusion="success"), mk("Audit saldo", 21)]}, sha, "refs/heads/main", "workflow_dispatch", 0)
# M-6: duplikat (id, run_attempt) dengan status/conclusion berbeda -> DITOLAK (ambigu)!
run("m6_ambiguous_duplicate_id", {"total_count": 3, "workflow_runs": [mk("Tes SakuStok", 30, 1, conclusion="success"), mk("Tes SakuStok", 30, 1, conclusion="failure"), mk("Audit saldo", 31)]}, sha, "refs/heads/main", "workflow_run", 1, "ambigu")
# JSON tanpa workflow_runs -> fail-closed
run("malformed_payload", {"message": "API rate limit"}, sha, "refs/heads/main", "workflow_dispatch", 1, "total_count")
# SR-1: pagination >100 run, total_count mismatch, page failure, missing total_count, ambiguous across pages
run("sr1_missing_total_count", {"workflow_runs": [mk("Tes SakuStok", 10), mk("Audit saldo", 11)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "total_count")
run("sr1_total_count_mismatch", {"total_count": 150, "workflow_runs": [mk("Tes SakuStok", 10), mk("Audit saldo", 11)]}, sha, "refs/heads/main", "workflow_dispatch", 1, "tidak lengkap")
run("sr1_empty_pages", [], sha, "refs/heads/main", "workflow_dispatch", 1, "kosong")
run("sr1_page2_api_error", [both_ok, {"message": "API rate limit"}], sha, "refs/heads/main", "workflow_dispatch", 1, "Halaman API ke-2")
page1_ok = {"total_count": 125, "workflow_runs": [mk("Other", i) for i in range(1, 100)] + [mk("Tes SakuStok", 100, conclusion="failure")]}
page2_ok = {"total_count": 125, "workflow_runs": [mk("Other", i) for i in range(101, 124)] + [mk("Audit saldo", 124), mk("Tes SakuStok", 125, conclusion="success")]}
run("sr1_pagination_125_runs_page2_success", [page1_ok, page2_ok], sha, "refs/heads/main", "workflow_dispatch", 0)
page2_fail = {"total_count": 125, "workflow_runs": [mk("Other", i) for i in range(101, 124)] + [mk("Audit saldo", 124), mk("Tes SakuStok", 125, conclusion="failure")]}
run("sr1_pagination_125_runs_page2_failure", [page1_ok, page2_fail], sha, "refs/heads/main", "workflow_dispatch", 1, "failure")
page2_shift = {"total_count": 126, "workflow_runs": page2_ok["workflow_runs"]}
run("sr1_total_count_shift_across_pages", [page1_ok, page2_shift], sha, "refs/heads/main", "workflow_dispatch", 1, "berubah saat pagination")
page1_dup = {"total_count": 3, "workflow_runs": [mk("Tes SakuStok", 50, 1, conclusion="success"), mk("Audit saldo", 51)]}
page2_dup = {"total_count": 3, "workflow_runs": [mk("Tes SakuStok", 50, 1, conclusion="failure")]}
run("sr1_ambiguous_across_pages", [page1_dup, page2_dup], sha, "refs/heads/main", "workflow_dispatch", 1, "ambigu")
print(f"  ok   seluruh {ci_count} kasus CI gate H-1/M-6/SR-1 lulus")
PY
then
    :
else
    bad "satu atau lebih uji CI gate check-ci-runs.py gagal"
fi

# SR-7 & SR-9: uji langsung sumber validasi tunggal deploy/verify-host-fingerprint.sh.
fp_script="$repo/deploy/verify-host-fingerprint.sh"
if command -v ssh-keygen >/dev/null 2>&1; then
    mkdir -p "$work/fp"
    ssh-keygen -q -t ed25519 -N "" -C "host1" -f "$work/fp/k1"
    ssh-keygen -q -t ed25519 -N "" -C "host2" -f "$work/fp/k2"
    printf 'sakustok.id %s\n' "$(cat "$work/fp/k1.pub")" > "$work/fp/known1"
    printf 'sakustok.id %s\nother.host %s\n' "$(cat "$work/fp/k1.pub")" "$(cat "$work/fp/k2.pub")" > "$work/fp/known_multi"
    fp1="$(ssh-keygen -lf "$work/fp/known1" | awk '{print $2}')"
    fp2="$(ssh-keygen -lf "$work/fp/k2.pub" | awk '{print $2}')"

    bash "$fp_script" "$work/fp/known1" "$fp1" >/dev/null \
        && pass "verify-host-fingerprint menerima known_hosts tunggal yang cocok (SR-7)" \
        || bad "verify-host-fingerprint menolak kunci valid"
    expect_fp_reject() {
        local label="$1" kh="$2" fp="$3" pat="$4" out="" rc=0
        out="$(bash "$fp_script" "$kh" "$fp" 2>&1)" || rc=$?
        [ "$rc" -ne 0 ] && printf '%s' "$out" | grep -q "$pat" \
            && pass "verify-host-fingerprint $label ditolak" \
            || bad "verify-host-fingerprint $label gagal tak terduga (rc=$rc): $out"
    }
    expect_fp_reject "fingerprint kosong" "$work/fp/known1" "" "kosong"
    expect_fp_reject "format tidak valid" "$work/fp/known1" "SHA256:short" "format"
    expect_fp_reject "fingerprint salah" "$work/fp/known1" "$fp2" "tidak cocok"
    expect_fp_reject "known_hosts multi-baris tidak dipin (SR-9)" "$work/fp/known_multi" "$fp1" "kunci lain"
else
    echo "GAGAL: ssh-keygen diperlukan untuk kunci sementara" >&2
    exit 1
fi

# --- 2C. Uji authorize-deploy.sh (M-5/L-5/SR-2/SR-3) di HOME sementara --------
printf 'Keamanan authorize-deploy.sh\n'
if [ "$(uname -o 2>/dev/null || true)" = Msys ]; then
    printf '  lewati: /usr/bin/flock tidak tersedia di Windows MSYS2; jalankan di Linux/CI\n'
else
auth_script="$repo/deploy/authorize-deploy.sh"
valid_ed_body="$(printf '%s' "AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl")"
auth_home="$work/auth-home"
mkdir -p "$auth_home/sakustok/deploy" "$auth_home/.ssh"
touch "$auth_home/sakustok/deploy/remote-release.sh" "$auth_home/sakustok/deploy/release-command.sh" \
      "$auth_home/sakustok/deploy/validate-archive.sh" "$auth_home/sakustok/deploy/backup-database.php"

expect_auth_reject() {
    local label="$1" b64="$2" pattern="$3" target_home="${4:-$auth_home}"
    local out rc=0
    out="$(HOME="$target_home" bash "$auth_script" "$b64" 2>&1)" || rc=$?
    if [ "$rc" -eq 0 ]; then
        bad "authorize-deploy $label: diterima padahal harus ditolak"
    elif printf '%s' "$out" | grep -q "$pattern"; then
        pass "authorize-deploy $label ditolak"
    else
        bad "authorize-deploy $label: pesan tak terduga: $out"
    fi
}

valid_b64="$(printf 'ssh-ed25519 %s deploy@ci' "$valid_ed_body" | base64 -w0)"
keys="$auth_home/.ssh/authorized_keys"
options="no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding"
path="$auth_home/sakustok/deploy/release-command.sh"
legacy="$options,command=\"bash $path\""
current="$options,command=\"/usr/bin/bash $path\""
managed="$current ssh-ed25519 $valid_ed_body sakustok-deploy"
other_key_line="$(cat "$work/fp/k2.pub")"
other_body="$(awk '{print $2}' "$work/fp/k2.pub")"
old_body="$(awk '{print $2}' "$work/fp/k1.pub")"
expected="$work/expected-keys"

# C-1. Tanpa berkas awal, komentar masukan diganti penanda tetap.
HOME="$auth_home" bash "$auth_script" "$valid_b64" >/dev/null
printf '%s\n' "$managed" > "$expected"
cmp -s "$expected" "$keys" && pass "satu kunci baru dengan marker" || bad "marker kunci baru"
[ "$(stat -c %a "$keys")" = 600 ] && [ "$(stat -c %a "$auth_home/.ssh")" = 700 ] \
    && pass "izin authorized_keys 600 dan .ssh 700" || bad "izin rotasi"

# Entri lain mencakup komentar marker, forced command mirip, dan komentar biasa.
printf '%s\n' "$other_key_line" "# sakustok-deploy" \
    "ssh-ed25519 $other_body sakustok-deploy" \
    "$options,command=\"bash $path.other\" ssh-ed25519 $other_body admin" > "$expected"
{
    printf '%s\n' "$legacy ssh-ed25519 $old_body deploy@ci"
    cat "$expected"
    printf '%s\n' "$current ssh-ed25519 $old_body" "$current ssh-ed25519 $old_body sakustok-deploy"
} >> "$keys"
printf '%s\n' "$managed" >> "$expected"
no_comment="$(printf 'ssh-ed25519 %s\n' "$valid_ed_body" | base64 -w0)"
for input in "$no_comment" "$valid_b64"; do
    HOME="$auth_home" bash "$auth_script" "$input" >/dev/null
    cmp -s "$expected" "$keys" && pass "rotasi mempertahankan semua entri lain dan tepat satu kunci deploy" \
        || bad "rotasi kehilangan kunci lain atau menyisakan duplikat"
done

# C-2. Injeksi hanya di HOME uji. Dua mktemp untuk decode harus tetap berhasil.
fault_bin="$work/fault-bin"
mkdir "$fault_bin"
cat > "$fault_bin/mktemp" <<'SH'
#!/usr/bin/env bash
if [ "$1" = "$HOME/.ssh/authorized_keys.XXXXXX" ]; then
    printf '%s\n' "$1" > "$HOME/mktemp.called"
    exit 73
fi
exec /usr/bin/mktemp "$@"
SH
chmod +x "$fault_bin/mktemp"
PATH="$fault_bin:$PATH" expect_auth_reject "mktemp authorized_keys" "$valid_b64" "Gagal membuat berkas sementara di"
grep -Fxq "$keys.XXXXXX" "$auth_home/mktemp.called" && cmp -s "$expected" "$keys" \
    && pass "mktemp target gagal dan kunci lama utuh" || bad "injeksi mktemp atau preservasi gagal"

# Gagal setelah menulis sebagian atau tepat saat rename. Jangan pernah pasang hasil parsial.
for fault in awk mv; do
    mkdir "$work/fail-$fault"
    printf '%s\n' '#!/usr/bin/env bash' 'printf "parsial\n"' 'exit 74' > "$work/fail-$fault/$fault"
    chmod +x "$work/fail-$fault/$fault"
    pattern="Gagal menyalin kunci"
    if [ "$fault" = mv ]; then pattern="Gagal mengganti"; fi
    PATH="$work/fail-$fault:$PATH" expect_auth_reject "$fault gagal" "$valid_b64" "$pattern"
    cmp -s "$expected" "$keys" && ! compgen -G "$keys.*" >/dev/null \
        && pass "kunci lama utuh dan temp bersih setelah $fault gagal" || bad "preservasi setelah $fault"
done

b64_nul="$(printf 'ssh-ed25519 %s ok\x00evil' "$valid_ed_body" | base64 -w0)"
b64_newline="$(printf 'ssh-ed25519 %s ok\ncommand="/bin/sh" ssh-ed25519 %s evil' "$valid_ed_body" "$valid_ed_body" | base64 -w0)"
b64_two_lines="$(printf 'ssh-ed25519 %s ok\nssh-ed25519 %s evil\n' "$valid_ed_body" "$valid_ed_body" | base64 -w0)"
b64_cr="$(printf 'ssh-ed25519 %s ok\r' "$valid_ed_body" | base64 -w0)"
b64_option="$(printf 'command="/bin/sh" ssh-ed25519 %s evil' "$valid_ed_body" | base64 -w0)"
b64_extra="$(printf 'ssh-ed25519 %s ok extra_garbage' "$valid_ed_body" | base64 -w0)"
expect_auth_reject "byte NUL (SR-3)" "$b64_nul" "byte NUL"
expect_auth_reject "injeksi newline tersemat" "$b64_newline" "baris baru tersemat"
expect_auth_reject "dua baris key" "$b64_two_lines" "lebih dari satu baris"
expect_auth_reject "injeksi CR" "$b64_cr" "carriage return"
expect_auth_reject "opsi authorized_keys" "$b64_option" "tanpa opsi"
expect_auth_reject "karakter tambahan" "$b64_extra" "tanpa opsi"
expect_auth_reject "base64 kosong" "" "kosong"
expect_auth_reject "base64 newline mentah" "${valid_b64}"$'\n'"AAAA" "baris baru"
expect_auth_reject "base64 rusak" "not-valid-base64!!!" "tidak diizinkan"

# Pastikan authorized_keys tetap tidak berubah setelah seluruh penolakan.
if cmp -s "$expected" "$keys"; then
    pass "authorized_keys tetap utuh setelah seluruh penolakan validasi (SR-3)"
else
    bad "authorized_keys berubah setelah penolakan validasi"
fi

# SR-2: authorized_keys berupa direktori (meniru non-regular / gagal replacement) & chmod 000.
dir_home="$work/auth-dir-home"
mkdir -p "$dir_home/sakustok/deploy" "$dir_home/.ssh/authorized_keys"
touch "$dir_home/sakustok/deploy/remote-release.sh" "$dir_home/sakustok/deploy/release-command.sh" \
      "$dir_home/sakustok/deploy/validate-archive.sh" "$dir_home/sakustok/deploy/backup-database.php"
expect_auth_reject "authorized_keys direktori (SR-2)" "$valid_b64" "bukan berkas biasa" "$dir_home"

if [ "$(id -u)" -ne 0 ]; then
    ro_home="$work/auth-ro-home"
    mkdir -p "$ro_home/sakustok/deploy" "$ro_home/.ssh"
    touch "$ro_home/sakustok/deploy/remote-release.sh" "$ro_home/sakustok/deploy/release-command.sh" \
          "$ro_home/sakustok/deploy/validate-archive.sh" "$ro_home/sakustok/deploy/backup-database.php"
    printf '%s\n' "$other_key_line" > "$ro_home/.ssh/authorized_keys"
    chmod 000 "$ro_home/.ssh/authorized_keys"
    expect_auth_reject "authorized_keys tidak readable (SR-2)" "$valid_b64" "tidak dapat dibaca" "$ro_home"
    chmod 600 "$ro_home/.ssh/authorized_keys"
    grep -Fxq "$other_key_line" "$ro_home/.ssh/authorized_keys" \
        && pass "authorized_keys tidak hilang saat unreadable (SR-2)" \
        || bad "authorized_keys rusak saat unreadable"

else
    printf '  lewati uji chmod 000: berjalan sebagai root\n'
fi

# Tolak symlink sebelum chmod atau penggantian. Target harus tetap utuh.
link_home="$work/auth-link-home"
mkdir -p "$link_home/.ssh" "$work/link-target"
cp -R "$auth_home/sakustok" "$link_home/"
cp "$expected" "$work/link-target/authorized_keys"
ln -s "$work/link-target/authorized_keys" "$link_home/.ssh/authorized_keys"
expect_auth_reject "symlink authorized_keys" "$valid_b64" "symlink" "$link_home"
[ -L "$link_home/.ssh/authorized_keys" ] || bad "symlink authorized_keys tertimpa"
mv "$link_home/.ssh" "$link_home/previous"
chmod 755 "$work/link-target"
ln -s "$work/link-target" "$link_home/.ssh"
expect_auth_reject "symlink .ssh" "$valid_b64" "symlink" "$link_home"
[ "$(stat -c %a "$work/link-target")" = 755 ] && cmp -s "$expected" "$work/link-target/authorized_keys" \
    && pass "target symlink tidak berubah" || bad "target symlink berubah"

# L-5: tolak file wajib berupa symlink.
sym_home="$work/auth-sym-home"
mkdir -p "$sym_home/sakustok/deploy" "$sym_home/.ssh"
touch "$sym_home/sakustok/deploy/remote-release.sh" "$sym_home/sakustok/deploy/release-command.sh" \
      "$sym_home/sakustok/deploy/backup-database.php"
ln -s "$auth_home/sakustok/deploy/validate-archive.sh" "$sym_home/sakustok/deploy/validate-archive.sh"
expect_auth_reject "validator symlink (L-5)" "$valid_b64" "symlink" "$sym_home"
fi

# --- 3. Integrasi release-command.sh (forced command end-to-end) ---------------
printf 'Integrasi release-command.sh\n'
if [ "$(uname -o 2>/dev/null || true)" = Msys ]; then
    printf '  lewati: install -m dan flock POSIX tidak didukung penuh di Windows; jalankan di Linux/CI\n'
else
    php="$(command -v php || true)"
    good="$work/first/$sha.tar"

    pack() {
        tar --format=gnu --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner \
            -C "$1" -cf "$2" SHA256SUMS "$sha.tar"
    }
    stage() {
        local dir="$work/pkg-$1"
        rm -rf "$dir"
        mkdir -p "$dir"
        cp "$good" "$dir/$sha.tar"
        printf '%s  %s.tar\n' "$(sha_of "$dir/$sha.tar")" "$sha" > "$dir/SHA256SUMS"
        printf '%s' "$dir"
    }
    fresh_home() {
        fresh_home_dir="$work/home-$(printf '%s' "$1" | tr -c 'a-zA-Z0-9' '-')"
        rm -rf "$fresh_home_dir"
        mkdir -p "$fresh_home_dir/sakustok/deploy" "$fresh_home_dir/.sakustok" "$fresh_home_dir/deploy-releases-sakustok"
        printf 'APP_KEY=uji\n' > "$fresh_home_dir/sakustok/.env"
        cp "$validate_script" "$fresh_home_dir/sakustok/deploy/validate-archive.sh"
        chmod +x "$fresh_home_dir/sakustok/deploy/validate-archive.sh"
    }
    expect_cmd_reject() {
        local name="$1" pattern="$2" pkg="$3" target_home="${4:-}"
        local out
        if [ -z "$target_home" ]; then
            fresh_home "$name"
            target_home="$fresh_home_dir"
        fi
        if out="$(base64 < "$pkg" | HOME="$target_home" bash "$command_script" 2>&1)"; then
            bad "$name: paket diterima padahal harus ditolak"
        elif printf '%s' "$out" | grep -q "$pattern"; then
            pass "$name ditolak: $pattern"
        else
            bad "$name: ditolak dengan pesan tak terduga: $out"
        fi
    }

    # Argumen CLI harus ditolak.
    fresh_home cli-arg
    if out="$(base64 < "$work/first/release.tar" | HOME="$fresh_home_dir" bash "$command_script" extra-arg 2>&1)"; then
        bad "argumen CLI diterima padahal harus ditolak"
    elif printf '%s' "$out" | grep -q "Argumen tidak diizinkan"; then
        pass "argumen CLI ditolak"
    else
        bad "argumen CLI ditolak dengan pesan tak terduga: $out"
    fi

    # Kasus penolakan lewat release-command.sh -> validate-archive.sh.
    dir="$(stage checksum)"
    printf 'rusak\n' >> "$dir/$sha.tar"
    pack "$dir" "$work/cmd_checksum.tar"
    expect_cmd_reject "checksum salah" "Checksum paket tidak cocok" "$work/cmd_checksum.tar"

    # Paket tiga berkas.
    dir="$(stage tiga)"
    printf 'tambahan\n' > "$work/extra.txt"
    tar --format=gnu --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner \
        -C "$dir" -cf "$work/cmd_tiga.tar" SHA256SUMS "$sha.tar" -C "$work" extra.txt
    expect_cmd_reject "tiga berkas" "Paket harus memuat tepat dua berkas" "$work/cmd_tiga.tar"

    # Path traversal, symlink, dan file .env via release-command.sh -> validate-archive.sh.
    expect_cmd_reject "path traversal" "komponen path .." "$work/bad_pkg_dotdot_prefix.tar"
    expect_cmd_reject "symlink" "symlink, hardlink, atau tipe berkas khusus" "$work/bad_pkg_symlink.tar"
    expect_cmd_reject "file .env" "berkas environment" "$work/bad_pkg_env_root.tar"

    # Paket sah diterima; verifikasi keluar karena backup-database.php tidak ada di HOME uji (L-6)
    # serta tidak ada FD lock release-command.lock yang diwariskan ke proses anak (L-4).
    fresh_home sah
    if [ -n "$php" ]; then
        good_rc=0
        base64 < "$work/first/release.tar" | HOME="$fresh_home_dir" PHP_BIN="$php" bash "$command_script" > "$work/good.log" 2>&1 || good_rc=$?
        [ "$good_rc" -ne 0 ] && grep -q "Paket rilis terverifikasi: $sha" "$work/good.log" \
            && pass "paket sah lolos validasi dan checksum" \
            || bad "paket sah ditolak atau exit tak terduga (rc=$good_rc): $(cat "$work/good.log")"
        if grep -q "GAGAL\|Ditolak" "$work/good.log"; then
            bad "instalasi gagal pada validasi/guard (bukan ketiadaan server uji): $(cat "$work/good.log")"
        elif grep -q "backup-database.php" "$work/good.log"; then
            pass "berhenti tepat pada ketiadaan backup-database.php di HOME uji (L-6)"
        else
            bad "alasan berhenti paket sah tak terduga: $(cat "$work/good.log")"
        fi

        # Rerun identik lolos verifikasi & berhenti karena alasan yang sama (L-6).
        rerun_rc=0
        base64 < "$work/first/release.tar" | HOME="$fresh_home_dir" PHP_BIN="$php" bash "$command_script" > "$work/rerun.log" 2>&1 || rerun_rc=$?
        if [ "$rerun_rc" -ne 0 ] \
            && grep -q "Paket rilis terverifikasi: $sha" "$work/rerun.log" \
            && grep -q "backup-database.php" "$work/rerun.log" \
            && ! grep -q "GAGAL\|Ditolak" "$work/rerun.log"; then
            pass "rerun dengan isi identik lolos validasi (L-6)"
        else
            bad "rerun identik gagal tak terduga (rc=$rerun_rc): $(cat "$work/rerun.log")"
        fi

        # L-4 & SR-5: pastikan FD lock tidak diwariskan ke anak DAN induk tetap memegang flock eksklusif.
        fresh_home fd-check
        cat > "$fresh_home_dir/sakustok/deploy/backup-database.php" <<'PHP'
<?php
$lock = getenv('HOME') . '/.sakustok/release-command.lock';
$fds = @glob('/proc/self/fd/*') ?: [];
foreach ($fds as $fd) {
    $target = @readlink($fd);
    if ($target === $lock) {
        fwrite(STDERR, "FD_LEAK:$fd->$target\n");
        exit(9);
    }
}
$fh = fopen($lock, 'c');
if ($fh === false || flock($fh, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "PARENT_LOCK_NOT_HELD\n");
    exit(10);
}
fclose($fh);
echo "FD_CLEAN_AND_PARENT_LOCKED_BACKUP\n";
PHP
        cat > "$fresh_home_dir/sakustok/deploy/remote-release.sh" <<'SH'
#!/usr/bin/env bash
set -euo pipefail
lock="$HOME/.sakustok/release-command.lock"
for fd in /proc/self/fd/*; do
    target="$(readlink "$fd" 2>/dev/null || true)"
    if [ "$target" = "$lock" ]; then
        echo "FD_LEAK:$fd->$target" >&2
        exit 9
    fi
done
if /usr/bin/flock -n "$lock" true 2>/dev/null; then
    echo "PARENT_LOCK_NOT_HELD" >&2
    exit 10
fi
echo "FD_CLEAN_AND_PARENT_LOCKED_REMOTE"
SH
        chmod +x "$fresh_home_dir/sakustok/deploy/remote-release.sh"
        if fd_out="$(base64 < "$work/first/release.tar" | HOME="$fresh_home_dir" PHP_BIN="$php" bash "$command_script" 2>&1)"; then
            if printf '%s' "$fd_out" | grep -q "FD_CLEAN_AND_PARENT_LOCKED_BACKUP" \
                && printf '%s' "$fd_out" | grep -q "FD_CLEAN_AND_PARENT_LOCKED_REMOTE"; then
                pass "FD lock tidak diwariskan dan induk tetap memegang flock (L-4/SR-5)"
            else
                bad "output uji FD lock/parent flock tidak lengkap: $fd_out"
            fi
        else
            bad "uji FD lock/parent flock (L-4/SR-5) gagal: $fd_out"
        fi
    else
        printf '  lewati paket sah, rerun & uji FD lock: php tidak tersedia di PATH\n'
    fi

    # Arsip berbeda untuk SHA yang sama (uji mandiri SR-6 — tidak bergantung pada fd-check).
    fresh_home berbeda
    base64 < "$work/first/release.tar" | HOME="$fresh_home_dir" PHP_BIN="${php:-/bin/false}" bash "$command_script" > "$work/berbeda_seed.log" 2>&1 || true
    if ! grep -q "Paket rilis terverifikasi: $sha" "$work/berbeda_seed.log"; then
        bad "seed uji arsip berbeda gagal: $(cat "$work/berbeda_seed.log")"
    else
        old_sum="$(sha_of "$good")"
        dir="$(stage berbeda)"
        mkdir -p "$work/diff_tree"
        tar -xf "$good" -C "$work/diff_tree"
        printf 'ubah\n' > "$work/diff_tree/README-diff.txt"
        (cd "$work/diff_tree" && find . -mindepth 1 -maxdepth 1 -printf '%P\0' | LC_ALL=C sort -z) > "$work/diff.list"
        tar --format=gnu --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner --mode='u=rwX,go=rX' \
            -C "$work/diff_tree" --null -T "$work/diff.list" -cf "$dir/$sha.tar"
        new_sum="$(sha_of "$dir/$sha.tar")"
        printf '%s  %s.tar\n' "$new_sum" "$sha" > "$dir/SHA256SUMS"
        pack "$dir" "$work/berbeda.tar"
        diff_rc=0
        out="$(base64 < "$work/berbeda.tar" | HOME="$fresh_home_dir" bash "$command_script" 2>&1)" || diff_rc=$?
        if [ "$diff_rc" -eq 0 ]; then
            bad "arsip berbeda untuk SHA sama diterima padahal harus ditolak"
        elif printf '%s' "$out" | grep -q "sudah memiliki arsip berbeda" \
            && printf '%s' "$out" | grep -q "Arsip tersimpan: $old_sum" \
            && printf '%s' "$out" | grep -q "Arsip dikirim : $new_sum"; then
            pass "arsip berbeda untuk SHA sama ditolak dengan pesan old_sum/new_sum (SR-6)"
        else
            bad "arsip berbeda ditolak tanpa pesan old_sum/new_sum lengkap: $out"
        fi
    fi
fi

printf '\n'
if [ "$failures" -ne 0 ]; then
    printf '%s uji gagal\n' "$failures" >&2
    exit 1
fi
printf 'Semua uji deploy lolos\n'
