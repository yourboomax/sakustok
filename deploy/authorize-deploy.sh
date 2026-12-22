#!/usr/bin/env bash
# Jalankan saat pemasangan atau rotasi di server sebagai omnisaku untuk mengizinkan kunci deploy SakuStok.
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
RAW_KEY=""
CLEAN_KEY=""
TEMP=""
cleanup() {
    rm -f "$RAW_KEY" "$CLEAN_KEY"
    if [ -n "$TEMP" ]; then
        rm -f "$TEMP"
    fi
}
trap cleanup EXIT
RAW_KEY="$(mktemp)"
CLEAN_KEY="$(mktemp)"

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

# 3. Jangan ikuti symlink atau membuat authorized_keys kosong jika rotasi gagal.
ssh_dir="$HOME_DIR/.ssh"
[ ! -L "$ssh_dir" ] || fail "$ssh_dir berupa symlink"
mkdir -p "$ssh_dir" || fail "Gagal membuat direktori $ssh_dir"
chmod 700 "$ssh_dir" || fail "Gagal mengatur izin direktori $ssh_dir"
# Serialkan rotasi pada direktori yang tetap sama saat inode authorized_keys berganti.
exec {lock_fd}<"$ssh_dir"
/usr/bin/flock -w 10 "$lock_fd" || fail "Gagal mengunci $ssh_dir"
if [ -e "$KEYS" ] || [ -L "$KEYS" ]; then
    [ -f "$KEYS" ] && [ ! -L "$KEYS" ] || fail "$KEYS bukan berkas biasa atau berupa symlink"
    [ -r "$KEYS" ] || fail "$KEYS tidak dapat dibaca"
fi

# 4. Kenali hanya entri dengan opsi, interpreter dan jalur persis buatan skrip ini.
options="no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding"
command_path="$APP/deploy/release-command.sh"
legacy="$options,command=\"bash $command_path\""
current="$options,command=\"/usr/bin/bash $command_path\""
TEMP="$(mktemp "$KEYS.XXXXXX")" || fail "Gagal membuat berkas sementara di $ssh_dir"
chmod 600 "$TEMP" || fail "Gagal mengatur izin berkas sementara"

if [ -f "$KEYS" ]; then
    LC_ALL=C awk -v old="$legacy" -v new="$current" '
        index($0, old " ssh-ed25519 ") == 1 { next }
        index($0, new " ssh-ed25519 ") == 1 { next }
        { print }
    ' < "$KEYS" > "$TEMP" || fail "Gagal menyalin kunci lain dari $KEYS"
fi

# Ganti komentar masukan dengan marker tetap, termasuk bila masukan tanpa komentar.
key="$(cat "$CLEAN_KEY")" || fail "Gagal membaca kunci baru"
IFS=' ' read -r kind body comment <<< "$key"
[ "$kind" = ssh-ed25519 ] && [ -n "$body" ] || fail "Gagal membaca kunci baru"
printf '%s %s %s %s\n' "$current" "$kind" "$body" "$MARKER" >> "$TEMP" \
    || fail "Gagal menulis entri kunci baru ke berkas sementara"
mv -fT "$TEMP" "$KEYS" || fail "Gagal mengganti $KEYS secara atomik"
TEMP=""
echo "Kunci deploy SakuStok terpasang dengan forced command."
