# Laporan Remediasi Keamanan — SakuStok P0-2 Deployment Hardening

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

## Tindak lanjut [review pertama](P0-2_INDEPENDENT_REVIEW.md)

| Temuan | Lokasi setelah rebase | Perubahan dan cara verifikasi |
| --- | --- | --- |
| H-1 | `.github/workflows/deploy.yml:23-115` | Pemicu manual dibatasi ke main. Kedua pemicu memeriksa SHA checkout dan hasil push yang sama. |
| M-1 | `deploy/test-release.sh:1217-1407` | NOT RUN di Windows. Uji penerima rilis lengkap di Ubuntu. |
| M-2 | `deploy/validate-archive.sh:42-304,336-342,391-399` | Pemindai header menolak typeflag di luar allowlist pada kedua lapisan TAR, lalu `tar -tvf` memeriksa tipe dan izin sebagai lapisan kedua. |
| M-3 | `deploy/validate-archive.sh:42-304,321-334,376-389` | Pindai setiap header sebelum ekstraksi: magic GNU, allowlist typeflag, field numerik kanonik, linkname, uname, gname, nomor device dan area ekstensi GNU kosong. Tolak byte bukan nol setelah dua blok nol pertama. Nama dan ukuran hasil pemindaian wajib sama dengan GNU tar. Jaminan ini berlaku untuk pembacaan tanpa `tar -i`. |
| M-4 | `deploy/validate-archive.sh:434-449` | Izinkan templat .env.example di root. Tolak varian environment lain. |
| M-5 | `deploy/authorize-deploy.sh:25-69` | Tolak opsi tambahan, byte NUL, CR, LF tersemat dan lebih dari satu baris. |
| M-6 | `deploy/check-ci-runs.py:76-155` | Urutkan berdasarkan id dan run_attempt. Tolak hasil ambigu. |
| L-1 | `deploy/validate-archive.sh:451-465` | Tolak kredensial, dump, data runtime dan berkas berisiko pada hasil build. |
| L-2 | `deploy/validate-archive.sh:410-419` | Periksa setiap komponen jalur, termasuk titik dan awalan tanda hubung. |
| L-3 | `deploy/verify-host-fingerprint.sh:8-39` | Periksa format dan kesesuaian fingerprint. Workflow memakai helper yang sama pada baris 161. |
| L-4 | `deploy/release-command.sh:36-40,59-62` | Proses anak menutup deskriptor. Konfirmasi flock induk di Ubuntu. |
| L-5 | `deploy/authorize-deploy.sh:15-17,71-82` | Tolak tautan simbolik pada skrip wajib, .ssh dan authorized_keys. |
| L-6 | `deploy/test-release.sh:1289-1317` | Uji paket sah dan rerun memeriksa status keluar dan alasan berhenti di HOME sementara. |

## Batas verifikasi

Uji di `deploy/test-release.sh:283-959` mencakup paket sintetis yang diterima, 102 paket lama yang ditolak dan 42 fixture kebijakan header TAR. Setiap kasus berjalan pada pemindai PHP dan Python. Uji `deploy/test-release.sh:960-1055` menggunakan data workflow sintetis dan kunci host sementara. Pengujian tersebut tidak menghubungi GitHub Actions atau host tujuan. Lihat [remediasi final](P0-2_FINAL_SECURITY_REMEDIATION_REPORT.md) untuk pengujian rotasi, pagination dan penguncian.
