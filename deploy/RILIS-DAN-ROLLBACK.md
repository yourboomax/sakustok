# Rilis dan rollback SakuStok

Prosedur singkat. Runbook lengkap adalah item P1-10.

## Rilis normal

1. Merge PR ke `main` setelah Tes SakuStok dan Audit saldo hijau.
2. Workflow **Deploy SakuStok** berjalan otomatis (workflow_run) untuk SHA itu:
   - `npm ci && npm run build`,
   - `deploy/build-release.sh` menyusun paket deterministik,
   - paket dikirim lewat kunci SSH dengan forced command `deploy/release-command.sh`,
   - server memverifikasi paket lalu menjalankan `deploy/remote-release.sh`.
3. Periksa bagian akhir log SSH: `Paket rilis terverifikasi: <sha>` dan
   `Rilis <sha pendek> terpasang dan diverifikasi`.
4. SHA yang terpasang tercatat di `~/sakustok/storage/app/deployed-sha.txt`.

## Rerun deploy untuk SHA yang sama

Deploy bisa diulang tanpa mengubah apa pun, karena paket untuk satu SHA selalu
identik byte demi byte:

1. GitHub Actions → **Deploy SakuStok** → **Run workflow** (workflow_dispatch).
   Bila `main` sudah bergerak, checkout rilis lama tidak mungkin lewat UI;
   jalankan ulang job lama dari halaman run (Re-run jobs) untuk SHA yang sama.
2. Arsip tersimpan di `~/deploy-releases-sakustok/<sha>.tar` dipakai ulang bila
   sha256-nya sama. `remote-release.sh` melewati instalasi bila SHA itu sudah
   terpasang.
3. Bila build aset berubah isinya (mis. lockfile berbeda, build tidak
   reprodusibel), server menolak dengan:
   `SHA yang sama sudah memiliki arsip berbeda` beserta kedua sha256.
   Jangan menghapus arsip lama tanpa memeriksa dulu rilis yang memakainya;
   lebih baik deploy SHA baru yang berisi perubahan tersebut.

## Rollback

Tidak ada tombol rollback otomatis. Rollback adalah rilis ulang ke SHA lama:

1. Pastikan commit target masih ada di `main` (riwayat tidak diubah).
2. Buat commit baru di `main` yang mengembalikan perubahan yang bermasalah
   (`git revert <sha>`), lalu biarkan deploy normal berjalan. Ini cara yang
   disarankan: migrasi database tidak dibatalkan otomatis.
2. Rilis ulang SHA lama lewat **Re-run jobs** pada run Deploy SakuStok lama
   (atau `workflow_dispatch` bila SHA itu yang sedang di checkout). Paket lama di
   `~/deploy-releases-sakustok/` akan dipakai ulang bila sha256-nya sama.
4. Database tidak dikembalikan otomatis. Backup pra-rilis dibuat oleh
   `deploy/backup-database.php` sebelum setiap rilis; pulihkan manual hanya bila
   memang perlu, setelah memeriksa data yang hilang.

## Uji lokal

```sh
npm run build
bash deploy/test-release.sh
```

Skrip itu membangun paket dua kali untuk commit yang sama (dengan timestamp
`public/build` yang sengaja diubah) dan membandingkan sha256. Uji ekstraksi
membuka paket luar dan arsip aplikasi dengan tar standar di direktori kosong,
memeriksa checksum, berkas aplikasi, tepat satu `public/build/manifest.json`
dan isi seluruh aset Vite termasuk CSS dan JS. Gunakan Python 3.9 atau lebih
baru. Jangan merangkai dua tar dengan menempelkan byte mentah karena pembaca
standar berhenti pada blok akhir arsip pertama. Selanjutnya skrip menjalankan
`release-command.sh` terhadap paket sah, path traversal, symlink, checksum
rusak, `.env`, paket tiga berkas, rerun identik, dan arsip berbeda untuk SHA
yang sama. Di Windows, bagian keamanan dilewati karena `install -m` tidak bisa
mengatur izin; jalankan di Linux/CI untuk pemeriksaan penuh.
