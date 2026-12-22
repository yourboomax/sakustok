# Laporan Remediasi Keamanan — SakuStok P0-2 Deployment Hardening

## Verifikasi lokal 22 Desember 2026

Basis integrasi `294b5a023110f1ecd26cd00d89825f65efb608cd`. Perubahan hanya di branch lokal. Push, PR, merge dan deploy menunggu persetujuan.

| Status | Lingkup | Hasil |
| --- | --- | --- |
| PASS | PHP Laragon 8.4.12 dan SQLite in-memory | 619 lulus, 7.480 assertion, termasuk `ReleaseRunbookTest` |
| PASS | Git Bash, `deploy/test-release.sh:75-724` | Rebuild, ekstraksi dan manifest, 102 kasus negatif validator, 24 kasus gerbang CI, 5 pemeriksaan fingerprint |
| PASS | Salinan scratch dari `deploy/test-release.sh:731-846` | 20 pemeriksaan dengan HOME sementara, tanpa flock, izin POSIX dan symlink |
| PASS | Validasi statis | 7 skrip Bash, 3 YAML, 1 helper dan 5 blok Python, git diff --check |
| FAIL | Tidak ada | 0 kegagalan |
| NOT RUN | 9 tes PHP | 5 memerlukan Chrome, 4 memerlukan MySQL InnoDB |
| NOT RUN | Ubuntu CI | Bagian 2C dan 3 lengkap di `deploy/test-release.sh:726-884,886-1076`, matriks PHP 8.2 dan 8.4 serta Audit saldo |

## Tindak lanjut [review pertama](P0-2_INDEPENDENT_REVIEW.md)

| Temuan | Lokasi setelah rebase | Perubahan dan cara verifikasi |
| --- | --- | --- |
| H-1 | `.github/workflows/deploy.yml:23-115` | Pemicu manual dibatasi ke main. Kedua pemicu memeriksa SHA checkout dan hasil push yang sama. |
| M-1 | `deploy/test-release.sh:886-1076` | NOT RUN di Windows. Uji penerima rilis lengkap di Ubuntu. |
| M-2 | `deploy/validate-archive.sh:221-226,272-280` | Periksa tipe dan izin entri pada kedua lapisan TAR. |
| M-3 | `deploy/validate-archive.sh:30-190,207-208,257-259` | Pindai header dan blok akhir sebelum ekstraksi. Tolak data tersembunyi. |
| M-4 | `deploy/validate-archive.sh:315-330` | Izinkan templat .env.example di root. Tolak varian environment lain. |
| M-5 | `deploy/authorize-deploy.sh:25-69` | Tolak opsi tambahan, byte NUL, CR, LF tersemat dan lebih dari satu baris. |
| M-6 | `deploy/check-ci-runs.py:76-155` | Urutkan berdasarkan id dan run_attempt. Tolak hasil ambigu. |
| L-1 | `deploy/validate-archive.sh:332-346` | Tolak kredensial, dump, data runtime dan berkas berisiko pada hasil build. |
| L-2 | `deploy/validate-archive.sh:291-300` | Periksa setiap komponen jalur, termasuk titik dan awalan tanda hubung. |
| L-3 | `deploy/verify-host-fingerprint.sh:8-39` | Periksa format dan kesesuaian fingerprint. Workflow memakai helper yang sama pada baris 161. |
| L-4 | `deploy/release-command.sh:36-40,59-62` | Proses anak menutup deskriptor. Konfirmasi flock induk di Ubuntu. |
| L-5 | `deploy/authorize-deploy.sh:15-17,71-82` | Tolak tautan simbolik pada skrip wajib, .ssh dan authorized_keys. |
| L-6 | `deploy/test-release.sh:958-986` | Uji paket sah dan rerun memeriksa status keluar dan alasan berhenti di HOME sementara. |

## Batas verifikasi

Uji di `deploy/test-release.sh:280-628` mencakup satu paket sintetis yang diterima dan 102 paket yang ditolak. Uji `deploy/test-release.sh:629-724` menggunakan data workflow sintetis dan kunci host sementara. Pengujian tersebut tidak menghubungi GitHub Actions atau host tujuan. Lihat [remediasi final](P0-2_FINAL_SECURITY_REMEDIATION_REPORT.md) untuk pengujian rotasi, pagination dan penguncian.
