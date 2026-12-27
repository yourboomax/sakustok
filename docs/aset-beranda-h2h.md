# Ilustrasi dan huruf beranda SakuStok

Beranda memakai ilustrasi asli yang dibuat dengan alat bawaan ImageGen. PNG transparan berukuran 1254 × 1254 piksel disimpan di folder hasil generasi sesi desain. Aplikasi hanya memuat dua versi WebP transparan yang dikodekan dengan cwebp.

- [Ukuran 512 piksel](../public/images/sakustok/dompet-digital-512.webp) untuk layar kecil.
- [Ukuran 960 piksel](../public/images/sakustok/dompet-digital-960.webp) untuk layar lebar dan layar dengan kerapatan piksel tinggi.

Ilustrasi bersifat dekoratif. Ukuran gambar ditentukan sebelum berkas diunduh dan peramban memilih salah satu ukuran melalui `srcset`. Logo SakuStok dan ikon kategori yang sudah ada tetap dipakai. Tiga ikon vektor tambahan membedakan [transfer pulsa](../public/images/sakustok/services/transfer.svg), [pulsa internasional](../public/images/sakustok/services/internasional.svg) dan [SMS](../public/images/sakustok/services/sms.svg).

Sora Variable dipakai untuk judul dan angka utama. Plus Jakarta Sans Variable dipakai untuk navigasi, isi, label dan tabel. Keduanya berasal dari paket Fontsource di `package.json`. Vite menyajikan berkas WOFF2 Latin dari domain aplikasi. Font angka memakai lebar tetap di area yang memperbandingkan nominal.

## Prompt ilustrasi

```text
Create a single premium 3D product illustration cutout for the right side of an Indonesian digital reseller website, transparent background, no backdrop and no text. A cohesive floating still life of an oversized open indigo violet wallet, seen in three-quarter view from the front with rounded soft-touch premium material, subtle double stitching around its outer seam and a small polished silver snap on a thick matching tab. A teal bank card and a thin pearlescent card peek from the wallet. Emerging playfully from the wallet is a substantial glossy off-white and lavender game controller with two deep purple sticks, simple plus-shaped d-pad and four small pastel action dots, no symbols. A small translucent faceted aqua game gem floats to the right, an upright golden-yellow SIM card with metallic contact grooves to the upper left. Two tiny scattered four-pointed glints. The wallet, controller and cards overlap realistically and form one strong, large, immediately recognizable silhouette. Art-directed like a high-budget contemporary fintech campaign. Beautiful tactile material differences, tiny highlights, realistic soft contact shadows and ambient occlusion, softbox light from top left, cool rim light, vibrant but disciplined palette using indigo #5145EB and mint #00B8A3 with warm gold accent. Clear focus even at small size. Compact balanced square composition, all elements fully visible with 6% breathing room around the silhouette. No humans, no brand names, no logos, no words or numbers, no typography, no background patterns, no badges or frames. Transparent alpha outside the subjects.
```
