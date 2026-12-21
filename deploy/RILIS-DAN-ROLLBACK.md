# Rilis dan rollback SakuStok

Gunakan [runbook rilis dan pemulihan](../docs/runbook-rilis.md) untuk prasyarat,
urutan pemasangan, rerun SHA yang sama, rollback kode, pemeriksaan layanan dan
diagnostik. Pastikan kedua workflow push di `main` berhasil pada SHA yang sama.
Rollback dilakukan melalui PR kompatibel dengan skema aktif. Pemulihan data
memerlukan verifikasi dan persetujuan terpisah.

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
