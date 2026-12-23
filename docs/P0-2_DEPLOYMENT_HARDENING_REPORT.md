# Laporan Implementasi — SakuStok P0-2 Deployment Hardening

## Verifikasi lokal 22 Desember 2026

Basis integrasi `294b5a023110f1ecd26cd00d89825f65efb608cd`. Final QA berjalan pada HEAD `4639e15b885356a6529b8c3239bb861f87424063`. Remediasi R1–R5 (kebijakan header TAR, regression test dan dokumentasi) diuji pada 22 dan 23 Desember di atas HEAD itu sebelum di-commit. Push, PR, merge dan deploy menunggu persetujuan. Semua hasil berasal dari Windows 11 dan Git Bash. Tidak ada hasil di bawah yang membuktikan perilaku Linux atau Ubuntu.

| Status | Lingkup | Hasil dan bukti |
| --- | --- | --- |
| PASS | Laravel, PHP Laragon 8.4.12, SQLite in-memory, Final QA | Pengulangan: 628 tes, 624 lulus, 4 dilewati, 7.601 assertion. Run pertama: 623 lulus, 1 error timeout Chrome, 4 dilewati, 7.577 assertion. Bukti berada di direktori QA lokal. R1–R5 tidak mengubah kode aplikasi PHP, sehingga suite penuh tidak diulang. |
| PASS | MySQL 8.4.3 InnoDB, PHP 8.4.12, Final QA | Keempat tes yang dilewati SQLite lulus di MySQL. WalletRace 3 tes dan 37 assertion, TripayRace 1 dan 11, SupplierRace 85 dan 987, WebhookRace 16 dan 145, dengan `--fail-on-skipped`. Hanya 105 tes race ini yang berjalan di MySQL. |
| PARTIAL PASS | Lima tes Chrome | Kelimanya lulus pada pengulangan. Tes konfirmasi pembelian di `MemberBrowserTest` gagal sekali karena timeout klik lalu lulus 3 dari 3 pengulangan. Penyebab belum didiagnosis sehingga tes ini dianggap flaky. |
| PASS | `ReleaseRunbookTest` setelah R3 | 1 lulus, 39 assertion. |
| PASS | `deploy/test-release.sh` Bagian 1, 2 dan 2B setelah R1–R2 final | Dua run terisolasi berturut-turut lulus dengan keluaran identik selain baris waktu, masing-masing sekitar 15 menit di Windows. Bagian 1 15 pemeriksaan. Bagian 2 menjalankan 102 kasus lama dan 42 fixture kebijakan header pada pemindai PHP dan Python dengan exit code dan pesan identik, tanpa envelope tersisa, ditambah nama 99 dan 100 byte yang diterima, mode auto tanpa php di PATH untuk 43 paket, dan isolasi `-I` pemindai Python. Bagian 2B 24 kasus gerbang CI dan 5 pemeriksaan fingerprint. |
| PARTIAL PASS | Pengulangan `deploy/test-release.sh` | Pada putaran pertama R1–R2, satu run gagal sekali di jalur Python kasus `storage_gitignore_dir` karena `envelope/SHA256SUMS` hilang di antara dua pemeriksaan berkas. Saat itu validator lain juga berjalan bersamaan. Dua run terisolasi berikutnya lulus, dan 80 percobaan terarah kasus yang sama tidak mereproduksinya; keluaran percobaan itu tidak disimpan. Penyebabnya belum terbukti, dan kegagalan serupa di CI akan menggagalkan job. Pada putaran kedua, dua run gagal karena uji kontrol isolasi Python memilih stub `python3` Windows; setelah kontrol diperbaiki, dua run final lulus. |
| PARTIAL PASS | Determinisme | Dua build `deploy/build-release.sh` atas `public/build` yang sama menghasilkan arsip dan paket identik byte demi byte. Determinisme Vite sendiri belum dibuktikan karena aset hanya dibangun sekali. |
| PASS | Python 3.9.25 | Lima heredoc dan satu helper `deploy/check-ci-runs.py` dikompilasi oleh interpreter 3.9.25. Pemindai Python validator dijalankan pada 3.9.25 terhadap arsip nyata, paket sah, serta fixture field size tidak kanonik, sparse, PAX dan desinkronisasi size. Final QA mencatat 24 kasus gerbang CI pada 3.9 tanpa menyimpan harness. |
| PASS | Validasi statis | `bash -n` pada 7 skrip deploy dan `git diff --check`. |
| PARTIAL PASS | C-1 dan C-2 | Potongan `deploy/authorize-deploy.sh` dijalankan di HOME sintetis Windows untuk dua rotasi dan injeksi kegagalan `mktemp`. Harness tidak disimpan. Skrip utuh belum dijalankan di Linux. |
| NOT RUN | Bagian 2C dan 3 `deploy/test-release.sh` | Dilewati di Windows. flock, izin POSIX, symlink, pewarisan deskriptor dan integrasi penerima rilis belum dieksekusi. |
| NOT RUN | PHP 8.2 | Tidak ada run lokal dengan PHP 8.2. |
| NOT RUN | Ubuntu CI | Tes SakuStok PHP 8.2 dan 8.4 serta Audit saldo MySQL 8.4 belum memiliki run GitHub Actions. Durasi `deploy/test-release.sh` di Linux belum diukur terhadap batas job 12 menit. |

Integrasi lokal pada `feat/ariq/p0-2-deployment-hardening` berasal dari baseline `77af1c42ed920822268ad7641cd3003740ff21b3`. Snapshot awal mencakup 15 file P0-2. Integrasi menambahkan perubahan pada runbook dari main sehingga cakupan menjadi 16 file. Empat dokumen lokal lainnya tetap di luar Git.

## Hasil integrasi

- `deploy/build-release.sh:48-115` memvalidasi aset, mengekstrak git archive ke direktori sementara dan mengemas ulang aplikasi serta aset dalam satu TAR. Uji memvariasikan waktu, urutan dan izin berkas.
- `deploy/test-release.sh:162-212` mempertahankan pemeriksaan PR #68. Ekstraksi biasa memeriksa checksum, tiga berkas aplikasi, tepat satu manifest, tipe CSS dan JS, referensi manifest serta kesamaan byte seluruh aset.
- `deploy/RILIS-DAN-ROLLBACK.md` tetap ringkas. [Runbook](runbook-rilis.md) memuat prosedur, batasan pemulihan dan diagnostik baca-saja. `deploy/remote-release.sh:45-49` memeriksa manifest sesudah ekstraksi.
- [Remediasi awal](P0-2_SECURITY_REMEDIATION_REPORT.md) dan [remediasi final](P0-2_FINAL_SECURITY_REMEDIATION_REPORT.md) memetakan temuan ke implementasi dan pengujian.
- `deploy/validate-archive.sh:42-304` menegakkan kebijakan header TAR R1 pada pemindai PHP dan Python. Kebijakan itu dirangkum di [runbook](runbook-rilis.md).

## Rotasi kunci dan simulasi kegagalan

**C-1.** `deploy/authorize-deploy.sh:71-107` mengunci direktori selama rotasi. Hanya entri dengan opsi persis dan perintah SakuStok melalui `bash` atau `/usr/bin/bash` yang diganti. Komentar masukan diganti marker tetap `sakustok-deploy`. Berkas baru berizin 600 disusun di direktori yang sama dan dipasang dengan rename setelah penulisan berhasil. Direktori berizin 700. Uji di `deploy/test-release.sh:1081-1116` membandingkan seluruh isi setelah dua rotasi, termasuk kunci pengguna lain dengan komentar marker dan perintah serupa.

**C-2.** Di `deploy/test-release.sh:1118-1145`, pengganti sementara `mktemp` meneruskan pembuatan dua berkas decode dan hanya menggagalkan template `authorized_keys.XXXXXX`. Uji memeriksa jejak pemanggilan, pesan kegagalan dan isi kunci lama. Kegagalan tulis parsial serta rename diuji terpisah. Uji izin baca dan symlink di `deploy/test-release.sh:1177-1215` memerlukan Linux non-root.

## Batas operasional

Pemasangan menimpa direktori aktif. Berkas lama bisa tertinggal dan kegagalan di tengah migrasi bisa memerlukan pemulihan manual. Backup berjalan juga untuk rerun identik. Verifikasi integritas dump, retensi, kesiapan skrip penerima dan kebijakan environment production memerlukan pemeriksaan operasional tersendiri. Tidak ada akses ke server dalam pengujian lokal.
