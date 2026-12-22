# Laporan Remediasi Keamanan Final — SakuStok P0-2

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

## Rotasi kunci dan simulasi kegagalan

**C-1.** `deploy/authorize-deploy.sh:71-107` mengunci direktori selama rotasi. Hanya entri dengan opsi persis dan perintah SakuStok melalui `bash` atau `/usr/bin/bash` yang diganti. Komentar masukan diganti marker tetap `sakustok-deploy`. Berkas baru berizin 600 disusun di direktori yang sama dan dipasang dengan rename setelah penulisan berhasil. Direktori berizin 700. Uji di `deploy/test-release.sh:750-785` membandingkan seluruh isi setelah dua rotasi, termasuk kunci pengguna lain dengan komentar marker dan perintah serupa.

**C-2.** Di `deploy/test-release.sh:787-814`, pengganti sementara `mktemp` meneruskan pembuatan dua berkas decode dan hanya menggagalkan template `authorized_keys.XXXXXX`. Uji memeriksa jejak pemanggilan, pesan kegagalan dan isi kunci lama. Kegagalan tulis parsial serta rename diuji terpisah. Uji izin baca dan symlink di `deploy/test-release.sh:846-884` memerlukan Linux non-root.

## Tindak lanjut [review kedua](P0-2_SECOND_INDEPENDENT_REVIEW.md)

| Temuan | Lokasi setelah rebase | Perubahan dan cara verifikasi |
| --- | --- | --- |
| SR-1 | `deploy/check-ci-runs.py:30-73` | Validasi jumlah hasil pada semua halaman. Pengambilan dan pengulangan ada di .github/workflows/deploy.yml pada baris 82-115. |
| SR-2 | `deploy/authorize-deploy.sh:71-107` | Kesalahan baca, salin, tulis atau rename membatalkan penggantian. |
| SR-3 | `deploy/authorize-deploy.sh:32-69` | Periksa byte hasil decode sebelum membacanya sebagai teks. |
| SR-4 | `deploy/test-release.sh:23-29,726-884,886-1076` | NOT RUN penuh di Windows. Runner Actions memerlukan Linux non-root, flock, PHP dan ssh-keygen. |
| SR-5 | `deploy/test-release.sh:987-1038` | Uji deskriptor dan kepemilikan lock induk dari dua proses anak. |
| SR-6 | `deploy/test-release.sh:1040-1069` | Uji konflik arsip di HOME tersendiri. Cocokkan kedua checksum dalam pesan penolakan. |
| SR-7 | `deploy/test-release.sh:696-724` | Panggil langsung helper fingerprint yang digunakan workflow. |
| SR-8 | `deploy/validate-archive.sh:104-109` | Periksa digit oktal sebelum konversi ukuran. |
| SR-9 | `deploy/verify-host-fingerprint.sh:22-37` | Tolak jika ada kunci host lain yang tidak cocok. |
| SR-10 | `deploy/test-release.sh:726-884,886-1076` | Bagian 2C menguji otorisasi dan Bagian 3 menguji penerima rilis. |

## Bukti yang masih diperlukan

`.github/workflows/tests.yml:22-24,63-64` menjalankan skrip lengkap pada Ubuntu untuk PHP 8.2 dan 8.4. Periksa hasil kedua bagian POSIX, lima tes peramban dan workflow Audit saldo pada MySQL 8.4 InnoDB. Hasil simulasi lokal tidak membuktikan izin, symlink atau perilaku flock di Ubuntu.
