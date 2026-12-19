# Panduan kontribusi SakuStok

Baca `AGENTS.md` dan `docs/PRD.md` sebelum mulai. Bagian 5 PRD (aturan bisnis kritis) wajib dipatuhi dan wajib punya test.

## Alur kerja tim

1. Ambil `main` terbaru: `git switch main && git pull`.
2. Buat branch per pekerjaan, misalnya `feature/cek-id-game` atau `fix/riwayat-deposit`.
3. Commit kecil dan jelas. Jangan commit `.env`, kunci API, file database, atau data pribadi.
4. Jalankan `php artisan test` sebelum push.
5. Buka Pull Request ke `main`. Tim `SakuStok Developers` otomatis diminta review.
6. Merge setelah CI hijau dan minimal satu rekan menyetujui. Repo memakai squash merge, dan branch otomatis terhapus setelah merge.

Jangan push langsung ke `main`. Paket GitHub Free belum bisa mengunci `main` untuk repo privat, jadi aturan ini dijaga bersama.

## Menjalankan lokal

Ikuti bagian "Lingkungan lokal" di `AGENTS.md` (XAMPP PHP 8.2, MariaDB, `npm run build`). Driver pemasok default lokal adalah mode uji, sehingga tidak ada transaksi nyata.

## Rilis ke sakustok.id

Deploy ke hosting dilakukan oleh pengelola server setelah PR di-merge ke `main`. Kredensial server dan Digiflazz tidak disimpan di repo.
