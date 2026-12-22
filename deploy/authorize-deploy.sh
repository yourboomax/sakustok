#!/usr/bin/env bash
# Jalankan SEKALI di server sebagai omnisaku untuk mengizinkan kunci deploy SakuStok.
# Kunci hanya bisa memasang rilis SakuStok (forced command), tanpa shell atau port forwarding.
set -Eeuo pipefail

PUBKEY_B64="${1-}"
HOME_DIR="$HOME"
APP="$HOME_DIR/sakustok"
MARKER="sakustok-deploy"
KEYS="$HOME_DIR/.ssh/authorized_keys"

fail() { printf 'Ditolak: %s\n' "$*" >&2; exit 1; }

case "$APP" in "$HOME_DIR/sakustok") ;; *) fail "Target tidak valid" ;; esac
for file in "$APP/deploy/remote-release.sh" "$APP/deploy/release-command.sh" "$APP/deploy/validate-archive.sh" "$APP/deploy/backup-database.php"; do
    [ -f "$file" ] && [ ! -L "$file" ] || fail "Skrip deploy belum terpasang atau berupa symlink: $file"
done
[ -x /usr/bin/bash ] || fail "/usr/bin/bash tidak ditemukan"
[ -x /usr/bin/flock ] || fail "/usr/bin/flock tidak ditemukan"
[ -x /usr/bin/base64 ] || fail "/usr/bin/base64 tidak ditemukan"
CMP_BIN="/usr/bin/cmp"
[ -x "$CMP_BIN" ] || CMP_BIN="$(command -v cmp || true)"
[ -n "$CMP_BIN" ] || fail "cmp tidak ditemukan"

# 1. Validasi input base64 sebelum decode (tolak kosong, NUL/CR/LF, karakter tidak valid).
[ -n "$PUBKEY_B64" ] || fail "Kunci publik base64 kosong"
case "$PUBKEY_B64" in
    *$'\n'*|*$'\r'*) fail "Input base64 memuat karakter baris baru" ;;
    *[!A-Za-z0-9+/=]*) fail "Input base64 memuat karakter tidak diizinkan" ;;
esac

# Decode ke berkas sementara agar byte NUL/CR/LF tidak hilang oleh command substitution.
RAW_KEY="$(mktemp)"
CLEAN_KEY="$(mktemp)"
TEMP=""
cleanup() {
    rm -f "$RAW_KEY" "$CLEAN_KEY"
    if [ -n "$TEMP" ]; then
        rm -f "$TEMP"
    fi
}
trap cleanup EXIT

printf '%s' "$PUBKEY_B64" | /usr/bin/base64 -d > "$RAW_KEY" || fail "Input base64 tidak valid"
[ -s "$RAW_KEY" ] || fail "Kunci publik hasil decode kosong"

# 2. Tolak byte NUL, CR, multi-baris, dan LF tersemat SEBELUM command substitution/pemrosesan teks.
if ! LC_ALL=C /usr/bin/tr -d '\000' < "$RAW_KEY" | "$CMP_BIN" -s - "$RAW_KEY"; then
    fail "Kunci publik memuat byte NUL"
fi
if ! LC_ALL=C /usr/bin/tr -d '\r' < "$RAW_KEY" | "$CMP_BIN" -s - "$RAW_KEY"; then
    fail "Kunci publik memuat karakter carriage return"
fi
line_count="$(/usr/bin/wc -l < "$RAW_KEY" | /usr/bin/tr -d ' ')"
if [ "$line_count" -gt 1 ]; then
    fail "Kunci publik tidak boleh lebih dari satu baris"
fi
if [ "$line_count" -eq 1 ]; then
    last_byte="$(tail -c 1 "$RAW_KEY" | od -An -tx1 | /usr/bin/tr -d ' \n')"
    [ "$last_byte" = "0a" ] || fail "Kunci publik memuat baris baru tersemat"
fi

# Hapus maksimal satu LF penutup lalu validasi format SSH Ed25519 langsung dari berkas (tanpa command substitution).
/usr/bin/tr -d '\n' < "$RAW_KEY" > "$CLEAN_KEY"
if ! LC_ALL=C /usr/bin/grep -Eq '^ssh-ed25519 [A-Za-z0-9+/]{60,128}={0,2}( [A-Za-z0-9._@:-]+)?$' "$CLEAN_KEY"; then
    fail "Kunci publik harus tepat satu ssh-ed25519 valid tanpa opsi authorized_keys"
fi

# 3. Siapkan direktori ~/.ssh dan validasi authorized_keys sebelum perubahan apa pun.
mkdir -p "$HOME_DIR/.ssh" || fail "Gagal membuat direktori $HOME_DIR/.ssh"
chmod 700 "$HOME_DIR/.ssh" || fail "Gagal mengatur izin direktori $HOME_DIR/.ssh"
if [ -e "$KEYS" ] || [ -L "$KEYS" ]; then
    [ -f "$KEYS" ] && [ ! -L "$KEYS" ] || fail "$KEYS bukan berkas biasa atau berupa symlink"
    [ -r "$KEYS" ] || fail "$KEYS tidak dapat dibaca"
else
    touch "$KEYS" || fail "Gagal membuat $KEYS"
    chmod 600 "$KEYS" || fail "Gagal mengatur izin $KEYS"
fi

# 4. Buat berkas sementara pada direktori/filesystem yang sama agar penggantian atomik.
BASE="no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding,command=\"/usr/bin/bash $APP/deploy/release-command.sh\""
TEMP="$(mktemp "$HOME_DIR/.ssh/authorized_keys.XXXXXX")" || fail "Gagal membuat berkas sementara di $HOME_DIR/.ssh"
chmod 600 "$TEMP" || fail "Gagal mengatur izin berkas sementara"

# Bedakan exit code grep: 0 = ada baris dipertahankan, 1 = tidak ada baris tersisa, >=2 = error I/O.
grep_rc=0
/usr/bin/grep -v "$MARKER" "$KEYS" > "$TEMP" || grep_rc=$?
if [ "$grep_rc" -ne 0 ] && [ "$grep_rc" -ne 1 ]; then
    fail "Gagal membaca $KEYS (grep exit $grep_rc)"
fi

{
    printf '%s ' "$BASE"
    cat "$CLEAN_KEY"
    printf '\n'
} >> "$TEMP" || fail "Gagal menulis entri kunci baru ke berkas sementara"

# Ganti authorized_keys secara atomik (hanya bila seluruh langkah sebelumnya berhasil).
mv -f "$TEMP" "$KEYS" || fail "Gagal mengganti $KEYS secara atomik"
TEMP=""
chmod 600 "$KEYS" || fail "Gagal mengatur izin akhir $KEYS"
echo "Kunci deploy SakuStok terpasang dengan forced command."
