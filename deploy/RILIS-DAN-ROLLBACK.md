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

Uji lokal memakai GNU tar dan Python 3.9 atau lebih baru. Skrip membandingkan
dua build, memeriksa checksum dan ekstraksi biasa, lalu memastikan satu manifest
serta seluruh aset Vite cocok. Uji validator, gerbang CI, dan fingerprint juga
berjalan di Git Bash. Di Ubuntu CI, Bagian 2C menguji rotasi kunci dan Bagian 3
menguji penerima rilis di HOME sementara dengan izin POSIX dan flock.
