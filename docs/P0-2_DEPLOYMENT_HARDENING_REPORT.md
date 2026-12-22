# Laporan Implementasi — SakuStok P0-2 Deployment Hardening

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

Integrasi lokal pada `feat/ariq/p0-2-deployment-hardening` berasal dari baseline `77af1c42ed920822268ad7641cd3003740ff21b3`. Snapshot awal mencakup 15 file P0-2. Integrasi menambahkan perubahan pada runbook dari main sehingga cakupan menjadi 16 file. Empat dokumen lokal lainnya tetap di luar Git.

## Hasil integrasi

- `deploy/build-release.sh:48-115` memvalidasi aset, mengekstrak git archive ke direktori sementara dan mengemas ulang aplikasi serta aset dalam satu TAR. Uji memvariasikan waktu, urutan dan izin berkas.
- `deploy/test-release.sh:159-209` mempertahankan pemeriksaan PR #68. Ekstraksi biasa memeriksa checksum, tiga berkas aplikasi, tepat satu manifest, tipe CSS dan JS, referensi manifest serta kesamaan byte seluruh aset.
- `deploy/RILIS-DAN-ROLLBACK.md` tetap ringkas. [Runbook](runbook-rilis.md) memuat prosedur, batasan pemulihan dan diagnostik baca-saja. `deploy/remote-release.sh:45-49` memeriksa manifest sesudah ekstraksi.
- [Remediasi awal](P0-2_SECURITY_REMEDIATION_REPORT.md) dan [remediasi final](P0-2_FINAL_SECURITY_REMEDIATION_REPORT.md) memetakan temuan ke implementasi dan pengujian.

## Rotasi kunci dan simulasi kegagalan

**C-1.** `deploy/authorize-deploy.sh:71-107` mengunci direktori selama rotasi. Hanya entri dengan opsi persis dan perintah SakuStok melalui `bash` atau `/usr/bin/bash` yang diganti. Komentar masukan diganti marker tetap `sakustok-deploy`. Berkas baru berizin 600 disusun di direktori yang sama dan dipasang dengan rename setelah penulisan berhasil. Direktori berizin 700. Uji di `deploy/test-release.sh:750-785` membandingkan seluruh isi setelah dua rotasi, termasuk kunci pengguna lain dengan komentar marker dan perintah serupa.

**C-2.** Di `deploy/test-release.sh:787-814`, pengganti sementara `mktemp` meneruskan pembuatan dua berkas decode dan hanya menggagalkan template `authorized_keys.XXXXXX`. Uji memeriksa jejak pemanggilan, pesan kegagalan dan isi kunci lama. Kegagalan tulis parsial serta rename diuji terpisah. Uji izin baca dan symlink di `deploy/test-release.sh:846-884` memerlukan Linux non-root.

## Batas operasional

Pemasangan menimpa direktori aktif. Berkas lama bisa tertinggal dan kegagalan di tengah migrasi bisa memerlukan pemulihan manual. Backup berjalan juga untuk rerun identik. Verifikasi integritas dump, retensi, kesiapan skrip penerima dan kebijakan environment production memerlukan pemeriksaan operasional tersendiri. Tidak ada akses ke server dalam pengujian lokal.
