#!/usr/bin/env bash
# Uji determinisme build-release.sh dan validasi fail-closed validate-archive.sh.
# Memakai arsip nyata dari git archive HEAD serta arsip sintetis berbahaya (tanpa menyentuh server/DB).
set -Eeuo pipefail

export LC_ALL=C
export TZ=UTC

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BUILD_SCRIPT="$ROOT/deploy/build-release.sh"
VALIDATE_SCRIPT="$ROOT/deploy/validate-archive.sh"
SHA="$(git -C "$ROOT" rev-parse HEAD)"
EPOCH="$(git -C "$ROOT" show -s --format=%ct "$SHA")"

PYTHON_BIN="${PYTHON_BIN:-}"
if [ -z "$PYTHON_BIN" ]; then
    if command -v python3 >/dev/null 2>&1; then
        PYTHON_BIN="python3"
    elif command -v python >/dev/null 2>&1; then
        PYTHON_BIN="python"
    else
        echo "GAGAL: python3/python diperlukan untuk membuat arsip uji sintetis" >&2
        exit 1
    fi
fi

tar --version | grep -q 'GNU tar' || { echo "GAGAL: memerlukan GNU tar" >&2; exit 1; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
pass() { printf 'PASS: %s\n' "$*"; }

# --- 1. Uji determinisme dua build dengan mtime, izin, dan urutan pembuatan file berbeda ---
mkdir -p "$TMP/build1/assets" "$TMP/build2/assets" "$TMP/out1" "$TMP/out2"
printf '{"resources/js/app.js":{"file":"assets/a-first.js"}}\n' > "$TMP/build1/manifest.json"
printf 'console.log("first");\n' > "$TMP/build1/assets/a-first.js"
printf 'body{color:#000}\n' > "$TMP/build1/assets/m-mid.css"
printf 'console.log("last");\n' > "$TMP/build1/assets/z-last.js"

# Buat build2 dalam urutan terbalik untuk membuktikan --sort=name bekerja.
printf 'console.log("last");\n' > "$TMP/build2/assets/z-last.js"
printf 'body{color:#000}\n' > "$TMP/build2/assets/m-mid.css"
printf 'console.log("first");\n' > "$TMP/build2/assets/a-first.js"
printf '{"resources/js/app.js":{"file":"assets/a-first.js"}}\n' > "$TMP/build2/manifest.json"

touch -d '2025-01-01 00:00:00 UTC' "$TMP/build1" "$TMP/build1/assets" "$TMP/build1/manifest.json" "$TMP/build1/assets/a-first.js" "$TMP/build1/assets/m-mid.css" "$TMP/build1/assets/z-last.js"
touch -d '2027-06-15 12:34:56 UTC' "$TMP/build2" "$TMP/build2/assets" "$TMP/build2/manifest.json" "$TMP/build2/assets/a-first.js" "$TMP/build2/assets/m-mid.css" "$TMP/build2/assets/z-last.js"

# Sengaja beri izin berbeda pada build2 untuk membuktikan normalisasi mode.
chmod 666 "$TMP/build2/manifest.json" || true

bash "$BUILD_SCRIPT" "$SHA" "$TMP/build1" "$TMP/out1" >/dev/null
bash "$BUILD_SCRIPT" "$SHA" "$TMP/build2" "$TMP/out2" >/dev/null

inner1="$(sha256sum "$TMP/out1/$SHA.tar" | awk '{print $1}')"
inner2="$(sha256sum "$TMP/out2/$SHA.tar" | awk '{print $1}')"
wrap1="$(sha256sum "$TMP/out1/release.tar" | awk '{print $1}')"
wrap2="$(sha256sum "$TMP/out2/release.tar" | awk '{print $1}')"

[ "$inner1" = "$inner2" ] || fail "Hash $SHA.tar berbeda: $inner1 vs $inner2"
[ "$wrap1" = "$wrap2" ] || fail "Hash release.tar berbeda: $wrap1 vs $wrap2"

tar -tvf "$TMP/out1/$SHA.tar" > "$TMP/list1.txt"
tar -tvf "$TMP/out2/$SHA.tar" > "$TMP/list2.txt"
cmp -s "$TMP/list1.txt" "$TMP/list2.txt" || fail "Metadata/urutan arsip berbeda antara build 1 dan build 2"
pass "Determinisme inner ($inner1) & wrapper ($wrap1) identik walau mtime berubah"

# Pastikan metadata owner=0/0 dan tidak ada awalan './' atau komponen non-normal.
if awk '$2 != "0/0" { found=1 } END { exit !found }' "$TMP/list1.txt"; then
    fail "Ditemukan owner/group selain 0/0 pada arsip"
fi
tar -tf "$TMP/out1/$SHA.tar" > "$TMP/paths1.txt"
for required in ".env.example" "bootstrap/cache/.gitignore" "storage/app/public/.gitignore" "storage/framework/cache/data/.gitignore" "public/build/manifest.json" "artisan"; do
    grep -Fxq "$required" "$TMP/paths1.txt" || fail "Berkas valid hilang dari arsip: $required"
done
expected_date="$(date -u -d "@$EPOCH" '+%Y-%m-%d %H:%M')"
if awk -v d="$expected_date" '$4 " " $5 != d { found=1 } END { exit !found }' "$TMP/list1.txt"; then
    fail "Ada entri dengan timestamp berbeda dari commit ($expected_date)"
fi
artisan_mode="$(awk '$6 == "artisan" { print $1 }' "$TMP/list1.txt")"
[ "$artisan_mode" = "-rwxr-xr-x" ] || fail "Izin executable artisan berubah: ${artisan_mode:-missing}"
pass "Metadata arsip terverifikasi: owner 0/0, timestamp commit $expected_date UTC, artisan $artisan_mode, berkas valid lengkap"

# --- 2. Arsip nyata git archive HEAD harus LOLOS validasi ---
verified="$(bash "$VALIDATE_SCRIPT" "$TMP/out1/release.tar" "$TMP/valid_work")"
[ "$verified" = "$SHA" ] || fail "SHA terverifikasi salah: $verified"
pass "Arsip nyata git archive HEAD diterima oleh validate-archive.sh ($verified)"

# --- 3. Uji kasus penolakan (path berbahaya, symlink, hardlink, file khusus, rahasia, runtime, envelope rusak) ---
PY_TMP="$TMP"
if command -v cygpath >/dev/null 2>&1; then
    PY_TMP="$(cygpath -w "$TMP")"
fi
"$PYTHON_BIN" - "$PY_TMP" "$SHA" "$VALIDATE_SCRIPT" <<'PY'
import hashlib, io, os, subprocess, sys, tarfile

tmp, sha, validator = sys.argv[1], sys.argv[2], sys.argv[3]
bash_bin = os.environ.get("BASH_BIN", "bash")

def make_envelope(inner_path, out_pkg, archive_name=None, extra_files=None, sums_override=None, envelope_mode="normal"):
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
            ti.mode = 0o644
            tf.addfile(ti, io.BytesIO(sums))
        if envelope_mode != "one_file":
            ti2 = tarfile.TarInfo(name=name)
            ti2.size = len(data)
            ti2.mode = 0o644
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

def make_inner(path, entries):
    with tarfile.open(path, "w", format=tarfile.GNU_FORMAT) as tf:
        # Always include a normal file alongside the bad entry so we prove targeted rejection.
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
                ti.size = len(payload)
                ti.mode = 0o644
                tf.addfile(ti, io.BytesIO(payload))
            elif kind == "dir":
                ti.type = tarfile.DIRTYPE
                ti.mode = 0o755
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

def expect_reject(label, pkg, work):
    res = subprocess.run([bash_bin, validator, os.path.basename(pkg), os.path.basename(work)], cwd=tmp, capture_output=True, text=True)
    if res.returncode == 0:
        raise AssertionError(f"SEHARUSNYA DITOLAK tetapi lolos: {label}")
    if "Ditolak:" not in res.stderr:
        raise AssertionError(f"Pesan penolakan tidak sesuai untuk {label}: rc={res.returncode} stderr={res.stderr!r}")

def expect_accept(label, pkg, work):
    res = subprocess.run([bash_bin, validator, os.path.basename(pkg), os.path.basename(work)], cwd=tmp, capture_output=True, text=True)
    if res.returncode != 0 or res.stdout.strip() != sha:
        raise AssertionError(f"SEHARUSNYA DITERIMA tetapi gagal: {label}: rc={res.returncode} out={res.stdout!r} err={res.stderr!r}")

# Positif: semua berkas valid repositori + folder storage/bootstrap .gitignore/.gitkeep.
good_inner = os.path.join(tmp, "good.tar")
good_pkg = os.path.join(tmp, "good_pkg.tar")
make_inner(good_inner, [
    ("file", ".env.example"),
    ("file", ".editorconfig"),
    ("file", ".htaccess"),
    ("file", "public/.htaccess"),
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
])
make_envelope(good_inner, good_pkg)
expect_accept("valid_repo_files", good_pkg, os.path.join(tmp, "w_good"))
print("PASS: Seluruh path valid (termasuk .env.example, bootstrap/cache/.gitignore, storage/**/.gitignore) diterima")

# Negatif: path berbahaya, tipe khusus, rahasia, runtime.
bad_cases = [
    ("abs_etc_passwd", [("file", "/etc/passwd")]),
    ("abs_app_file", [("file", "/app/index.php")]),
    ("dotdot_bare", [("file", "..")]),
    ("dotdot_prefix", [("file", "../evil.php")]),
    ("dotdot_middle", [("file", "app/../evil.php")]),
    ("dotdot_end", [("dir", "app/..")]),
    ("leading_dot_slash", [("file", "./composer.json")]),
    ("double_slash", [("file", "app//index.php")]),
    ("backslash", [("file", "app\\evil.php")]),
    ("newline_in_name", [("file", "app/evil\nname.php")]),
    ("symlink", [("symlink", "public/evil", "/etc/passwd")]),
    ("hardlink", [("hardlink", "evil.md", "README.md")]),
    ("fifo", [("fifo", "runtime.pipe")]),
    ("char_device", [("char", "dev_null")]),
    ("block_device", [("block", "dev_sda")]),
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
    ("auth_json", [("file", "auth.json")]),
    ("credentials_json", [("file", "credentials.json")]),
    ("netrc", [("file", ".netrc")]),
    ("htpasswd", [("file", ".htpasswd")]),
    ("sql_dump", [("file", "backup.sql")]),
    ("sql_gz_dump", [("file", "dump.sql.gz")]),
    ("sqlite_db", [("file", "database/database.sqlite")]),
    ("sqlite3_db", [("file", "app.sqlite3")]),
    ("raw_db", [("file", "data.db")]),
    ("dump_file", [("file", "prod.dump")]),
    ("log_file", [("file", "app.log")]),
    ("bootstrap_config_cache", [("file", "bootstrap/cache/config.php")]),
    ("bootstrap_packages_cache", [("file", "bootstrap/cache/packages.php")]),
    ("storage_laravel_log", [("file", "storage/logs/laravel.log")]),
    ("storage_deployed_sha", [("file", "storage/app/deployed-sha.txt")]),
    ("storage_private_file", [("file", "storage/app/private/secret.txt")]),
    ("storage_session_file", [("file", "storage/framework/sessions/abc123")]),
    ("storage_unknown_dir", [("file", "storage/other/file.txt")]),
    ("public_hot", [("file", "public/hot")]),
    ("public_storage", [("file", "public/storage/file.txt")]),
    ("git_dir", [("file", ".git/config")]),
    ("vendor_dir", [("file", "vendor/autoload.php")]),
    ("node_modules_dir", [("file", "node_modules/pkg/index.js")]),
    ("backups_dir", [("file", "sakustok-backups/pre-deploy.sql")]),
]

for idx, (label, entries) in enumerate(bad_cases):
    inner = os.path.join(tmp, f"bad_{idx}.tar")
    pkg = os.path.join(tmp, f"bad_pkg_{idx}.tar")
    make_inner(inner, entries)
    make_envelope(inner, pkg)
    expect_reject(label, pkg, os.path.join(tmp, f"w_bad_{idx}"))

# Kasus envelope rusak, checksum salah, nama SHA salah, arsip kosong, >100 MB.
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

print(f"PASS: Seluruh {len(bad_cases) + 10} kasus berbahaya dan envelope rusak ditolak")
PY
