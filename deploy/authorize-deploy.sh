#!/usr/bin/env bash
# Jalankan SEKALI di server sebagai omnisaku untuk mengizinkan kunci deploy SakuStok.
# Kunci hanya bisa memasang rilis SakuStok (forced command), tanpa shell atau port forwarding.
set -Eeuo pipefail

PUBKEY_B64="${1:?pakai: authorize-deploy.sh <isi kunci publik base64>}"
HOME_DIR="$HOME"
APP="$HOME_DIR/sakustok"
MARKER="sakustok-deploy"
KEYS="$HOME_DIR/.ssh/authorized_keys"

case "$APP" in "$HOME_DIR/sakustok") ;; *) echo "Target tidak valid" >&2; exit 1 ;; esac
for file in "$APP/deploy/remote-release.sh" "$APP/deploy/release-command.sh" "$APP/deploy/validate-archive.sh" "$APP/deploy/backup-database.php"; do
    [ -f "$file" ] || { echo "Skrip deploy belum terpasang: $file" >&2; exit 1; }
done
command -v /usr/bin/flock >/dev/null

PUBKEY="$(printf '%s' "$PUBKEY_B64" | /usr/bin/base64 -d)"
case "$PUBKEY" in ssh-ed25519\ *) ;; *) echo "Kunci publik tidak valid" >&2; exit 1 ;; esac

mkdir -p "$HOME_DIR/.ssh"
chmod 700 "$HOME_DIR/.ssh"
touch "$KEYS"
chmod 600 "$KEYS"

# Kunci dengan penanda ini diganti, bukan ditumpuk, agar rotasi cukup jalankan ulang skrip.
BASE="no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding,command=\"bash $APP/deploy/release-command.sh\""
TEMP="$(mktemp "$HOME_DIR/.ssh/authorized_keys.XXXXXX")"
trap 'rm -f "$TEMP"' EXIT
grep -v "$MARKER" "$KEYS" > "$TEMP" || true
printf '%s %s\n' "$BASE" "$PUBKEY" >> "$TEMP"
mv "$TEMP" "$KEYS"
chmod 600 "$KEYS"
echo "Kunci deploy SakuStok terpasang dengan forced command."
