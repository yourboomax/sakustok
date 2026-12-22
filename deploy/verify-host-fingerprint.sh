#!/usr/bin/env bash
# Sumber validasi tunggal fingerprint kunci host SSH (dipakai workflow deploy dan tes).
# Pemakaian: verify-host-fingerprint.sh <known-hosts-file> <expected-fingerprint>
set -Eeuo pipefail

export LC_ALL=C

KNOWN_HOSTS="${1:?pakai: verify-host-fingerprint.sh <known-hosts-file> <expected-fingerprint>}"
EXPECTED_FP="${2-}"
FP_REGEX='^(SHA256:[A-Za-z0-9+/]{43}=?|MD5:([0-9a-f]{2}:){15}[0-9a-f]{2})$'

fail() { printf 'Ditolak: %s\n' "$*" >&2; exit 1; }

[ -n "$EXPECTED_FP" ] || fail "DEPLOY_HOST_FINGERPRINT kosong"
printf '%s\n' "$EXPECTED_FP" | grep -Eq "$FP_REGEX" || fail "format DEPLOY_HOST_FINGERPRINT tidak valid"

[ -f "$KNOWN_HOSTS" ] && [ ! -L "$KNOWN_HOSTS" ] && [ -s "$KNOWN_HOSTS" ] \
    || fail "berkas known_hosts tidak ditemukan, berupa symlink, atau kosong"

command -v ssh-keygen >/dev/null 2>&1 || fail "ssh-keygen tidak tersedia"

fingerprints="$(ssh-keygen -lf "$KNOWN_HOSTS" 2>/dev/null)" || fail "gagal membaca fingerprint known_hosts"
[ -n "$fingerprints" ] || fail "known_hosts tidak memuat kunci host valid"

# Tolak jika ada baris kunci host yang tidak cocok dengan fingerprint yang dipin
# (mencegah kunci tak dikenal ikut diterima pada known_hosts multi-baris).
if ! printf '%s\n' "$fingerprints" | awk -v fp="$EXPECTED_FP" '
    NF >= 2 {
        count++
        if ($2 != fp) { bad = 1 }
    }
    END {
        if (count == 0 || bad) exit 1
    }
'; then
    fail "Fingerprint kunci host tidak cocok atau known_hosts memuat kunci lain yang tidak dipin"
fi

printf 'OK: fingerprint host cocok (%s)\n' "$EXPECTED_FP"
