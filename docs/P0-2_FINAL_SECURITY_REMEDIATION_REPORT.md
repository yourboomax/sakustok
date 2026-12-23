# Laporan Remediasi Keamanan Final — SakuStok P0-2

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

## Rotasi kunci dan simulasi kegagalan

**C-1.** `deploy/authorize-deploy.sh:71-107` mengunci direktori selama rotasi. Hanya entri dengan opsi persis dan perintah SakuStok melalui `bash` atau `/usr/bin/bash` yang diganti. Komentar masukan diganti marker tetap `sakustok-deploy`. Berkas baru berizin 600 disusun di direktori yang sama dan dipasang dengan rename setelah penulisan berhasil. Direktori berizin 700. Uji di `deploy/test-release.sh:1081-1116` membandingkan seluruh isi setelah dua rotasi, termasuk kunci pengguna lain dengan komentar marker dan perintah serupa.

**C-2.** Di `deploy/test-release.sh:1118-1145`, pengganti sementara `mktemp` meneruskan pembuatan dua berkas decode dan hanya menggagalkan template `authorized_keys.XXXXXX`. Uji memeriksa jejak pemanggilan, pesan kegagalan dan isi kunci lama. Kegagalan tulis parsial serta rename diuji terpisah. Uji izin baca dan symlink di `deploy/test-release.sh:1177-1215` memerlukan Linux non-root.

## Tindak lanjut [review kedua](P0-2_SECOND_INDEPENDENT_REVIEW.md)

| Temuan | Lokasi setelah rebase | Perubahan dan cara verifikasi |
| --- | --- | --- |
| SR-1 | `deploy/check-ci-runs.py:30-73` | Validasi jumlah hasil pada semua halaman. Pengambilan dan pengulangan ada di .github/workflows/deploy.yml pada baris 82-115. |
| SR-2 | `deploy/authorize-deploy.sh:71-107` | Kesalahan baca, salin, tulis atau rename membatalkan penggantian. |
| SR-3 | `deploy/authorize-deploy.sh:32-69` | Periksa byte hasil decode sebelum membacanya sebagai teks. |
| SR-4 | `deploy/test-release.sh:26-32,1057-1215,1217-1407` | NOT RUN penuh di Windows. Runner Actions memerlukan Linux non-root, flock, PHP dan ssh-keygen. |
| SR-5 | `deploy/test-release.sh:1318-1369` | Uji deskriptor dan kepemilikan lock induk dari dua proses anak. |
| SR-6 | `deploy/test-release.sh:1371-1400` | Uji konflik arsip di HOME tersendiri. Cocokkan kedua checksum dalam pesan penolakan. |
| SR-7 | `deploy/test-release.sh:1027-1055` | Panggil langsung helper fingerprint yang digunakan workflow. |
| SR-8 | `deploy/validate-archive.sh:146-147,159-163,238-239,254-257` | Periksa digit oktal sebelum konversi ukuran. |
| SR-9 | `deploy/verify-host-fingerprint.sh:22-37` | Tolak jika ada kunci host lain yang tidak cocok. |
| SR-10 | `deploy/test-release.sh:1057-1215,1217-1407` | Bagian 2C menguji otorisasi dan Bagian 3 menguji penerima rilis. |

## Remediasi R1–R5: sparse, PAX dan typeflag

Audit pra-PR 22 Desember 2026 menemukan bahwa validator menerima entri sparse GNU `S`, sparse PAX 0.0, 0.1 dan 1.0, header PAX `x` dan `g` serta typeflag `D`. Paket 10 KiB dapat membawa entri yang mengaku berukuran 2 GiB. Header PAX `size` juga dapat membuat GNU tar dan pemindai membaca batas entri berbeda, sehingga data setelah EOF menurut GNU tar lolos.

Review adversarial setelah putaran pertama R1 menemukan celah lanjutan. Field size berawalan NUL dibaca 512 oleh pemindai lama tetapi 0 oleh GNU tar. Gname berspasi juga menggeser kolom ukuran `tar -tvf`, sehingga header sparse atau PAX di dalam data entri lain tidak dipindai tetapi tetap diekstrak. Putaran kedua menutup celah ini dengan mewajibkan header kanonik.

| Butir | Lokasi | Perubahan dan verifikasi |
| --- | --- | --- |
| R1 | `deploy/validate-archive.sh:42-304` | Pemindai PHP dan Python membaca typeflag pada offset 156 dan magic GNU pada offset 257. Paket luar hanya menerima `0` dan NUL. Arsip rilis menerima `0`, NUL dan `5`. Field mode, uid, gid, size, mtime dan checksum wajib kanonik persis seperti keluaran GNU tar `--format=gnu`. Linkname, uname, gname, nomor device dan area ekstensi GNU 345-511 wajib kosong. Byte nama setelah NUL wajib kosong. Direktori wajib berakhiran garis miring dan berukuran nol. Pesan kedua pemindai identik, dan pemindai Python berjalan dengan `-I`. |
| R1 | `deploy/validate-archive.sh:321-334,376-389` | Nama dan ukuran hasil pemindaian harus sama dengan `tar -tf` dan `tar --numeric-owner -tvf` pada kedua lapisan. |
| R1 | `deploy/validate-archive.sh:367-373` | `SHA256SUMS` wajib tepat 111 byte dalam satu baris, lalu diverifikasi dengan `sha256sum --strict`. |
| R1 | `deploy/validate-archive.sh:30-40` | Envelope yang sempat diekstrak dihapus bila validasi gagal. |
| R2 | `deploy/test-release.sh:283-959` | Seluruh kasus lama dan 42 fixture baru berjalan pada kedua pemindai dengan exit code dan pesan identik. Fixture sparse asli dibuat oleh GNU tar, dan kandungan `S` atau `GNU.sparse` diperiksa langsung pada header. Kasus mencakup sparse 2 GiB, PAX sparse 0.0, 0.1 dan 1.0 bermagic GNU, header PAX `x` dan `g`, desinkronisasi size PAX, typeflag `7`, `D`, `V`, `K`, `A` dan `L`, field numerik tidak kanonik, uname, gname dan nomor device, byte nama setelah NUL, gabungan size, gname dan sparse dari review, `SHA256SUMS` dua baris atau CRLF, serta paket luar sparse, PAX dan direktori. Nama 99 dan 100 byte diterima. Mode auto tanpa php di PATH dibandingkan dengan pemindai Python untuk semua fixture tersebut. Di Linux, PATH tanpa php dibentuk lewat direktori shim, dan di CI kegagalannya menggagalkan uji. Isolasi `-I` dibuktikan dengan sitecustomize dari PYTHONPATH. |
| R3 | `docs/runbook-rilis.md:24-27` | Kebijakan typeflag dan header kanonik, batas path 100 byte dan cakupan jaminan akhir TAR. |

`VALIDATE_ARCHIVE_SCANNER` hanya memilih salah satu dari dua pemindai setara untuk pengujian. Nilai tak dikenal atau pemindai yang tidak tersedia membuat validasi gagal. Karena entri sparse ditolak dan ukuran dibaca dari field kanonik, total isi yang diekstrak tidak dapat melebihi ukuran paket 100 MB.

## Bukti yang masih diperlukan

`.github/workflows/tests.yml:22-24,63-64` menjalankan skrip lengkap pada Ubuntu untuk PHP 8.2 dan 8.4. Periksa hasil kedua bagian POSIX, lima tes peramban dan workflow Audit saldo pada MySQL 8.4 InnoDB. Hasil simulasi lokal tidak membuktikan izin, symlink atau perilaku flock di Ubuntu.
