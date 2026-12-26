# SakuStok — Financial Visibility M1

26 Desember 2026 · **PARTIAL — fungsi lokal teruji, latensi skala besar masih perlu ditangani** · Implementasi dan pengujian lokal. Belum ada persetujuan produksi.

## Baseline dan ruang lingkup

- Branch `feat/ariq/financial-visibility-m1` dibuat dari `origin/main` setelah fetch khusus main. Commit awal `0e29f3bf5b470c8a011113c6f66373fd10ae5e5b` adalah hasil squash PR #104. URL canonical `yourboomax/sakustok` dan origin `omnisaku/sakustok` menunjuk SHA main yang sama pada preflight.
- Tree lengkap `35a55d6edf138191657ceaa04672de1aa04bfed4` sesuai dengan awalan 39 karakter pada brief dan tree fitur audit sebelumnya. Branch lama tidak menjadi base. Main lokal tetap `14853978d70b033e2ddf8cdc859e4140bee5f0ff`.
- Perubahan mencakup layanan laporan, pembacaan bukti, dua halaman admin, komponen filter, tes dan laporan ini. Tidak ada migrasi, tabel baru, cache total, route baru, aksi koreksi biaya, akses provider nyata, perubahan deployment atau operasi publikasi.

## Tanggal dan ruang data

`FinancialReport` menggunakan `TradingMode::current()` untuk memilih lingkungan aplikasi yang aktif, sama dengan rekonsiliasi sebelumnya. Hanya transaksi mode production di lingkungan itu yang dihitung. Data mock terpisah dari live. Pengambilan laporan tidak menjalankan guard yang dapat menulis setting. Setiap laporan membaca dalam transaksi database. Konsistensi multi-query diuji pada SQLite dan MySQL dengan REPEATABLE READ. Konfigurasi READ COMMITTED perlu validasi tersendiri.

- D1. Penjualan sukses diakui sekali per ID berdasarkan finalized_at. Harga jual adalah transactions.price. Tidak ada join yang melipatgandakan omzet akibat callback berulang. Sukses tanpa waktu final tidak memiliki periode pengakuan dan perlu ditelusuri secara terpisah. Pending dihitung berdasarkan created_at. Transaksi gagal, pengembalian dana pada pesanan gagal, sandbox dan deposit tidak menyumbang penjualan.
- Pilihan hari ini (default), kemarin, 7 dan 30 hari termasuk hari ini, bulan berjalan sampai hari ini, bulan sebelumnya, atau rentang khusus maksimal 31 hari inklusif. Batas tengah malam Asia/Jakarta dikonversi ke UTC, awal inklusif dan awal hari setelah tanggal akhir eksklusif.
- D2. Seluruh penjualan sukses masuk omzet termasuk yang biaya pemasoknya belum pasti. D3. Keputusan operator tetap estimasi selama attempt yang mendasari transaksi bersifat transkripsi. Callback lanjutan tidak otomatis mengganti dasar biaya tersebut.
- Tabel reconciliations tetap berfungsi sebagai pembanding harian pemasok. Selisih agregat tidak membuktikan biaya transaksi individual. Laporan tidak melakukan mutasi saldo, settlement, refund, pergantian status, konsumsi grant atau I/O pemasok.

## Klasifikasi biaya

| Kategori | Keputusan |
|---|---|
| Terverifikasi | Attempt terakhir sukses dan telah dimulai, produk pemasok cocok, tidak ada token kirim aktif, ada bukti positif verified_provider. Identitas request dan respons, referensi, SKU, tujuan, status, RC, nilai aktual positif dan biaya tersimpan harus sesuai. Jumlah bukti, jangkar, MAC, rantai, cakupan attempt dan upaya gagal sebelumnya diperiksa. |
| Estimasi harga | Marker permanen audit_logs dengan subject_type transaction, action transaction.success_review dan JSON after.issues.price bernilai unverified. Teks bebas tidak dipakai. Ketiadaan harga tidak membuat perkiraan menjadi biaya pasti. |
| Estimasi operator | Attempt sukses dengan trust operator_transcription, termasuk jalur alternatif dual-control. |
| Tidak diketahui | Catatan lama tanpa bukti memadai, jalur yang tidak dikenali, bukti rusak atau persyaratan positif tidak terpenuhi. |
| Sengketa | conflict_at, transaction.conflict, bukti yang bertentangan atau ditolak karena identitas/usia, harga yang berbeda, atau transaction.review_required dan biaya di atas batas tanpa rekonsiliasi sah. Konflik tidak terhapus karena ada grant. |

`SupplierEvidence::verifyChain` berbagi pemeriksaan dengan jalur operasional. `ApprovalGrant::reconciledCosts` membaca approval_requests, keputusan approved dan executed_at, memeriksa MAC serta catatan approval.proposed. Hasil harus terikat ke order, member, buyer, attempt, referensi, produk, SKU, harga jual, biaya aktual, batas dan bukti yang sama. Laporan tidak mengonsumsi persetujuan. `TransactionProcessor::providerPrice` digunakan kembali untuk batas harga. SN, needs_review dan penutupan review tidak membuktikan biaya. Bukti yang tidak utuh dapat menurunkan klasifikasi menjadi tidak diketahui.

## Rumus dan antarmuka

- Omzet total = jumlah harga semua penjualan sukses. Omzet terverifikasi dan biaya terverifikasi hanya berasal dari kelompok yang sama. Laba kotor terverifikasi = omzet terverifikasi − biaya terverifikasi. Margin = 100 × laba kotor terverifikasi / omzet terverifikasi, atau “Tidak tersedia” saat penyebut nol. Margin negatif tetap terlihat.
- Omzet belum terverifikasi = omzet total − omzet terverifikasi. Jumlah transaksi belum terverifikasi mencakup kedua kategori estimasi, tidak diketahui dan sengketa. Eksposur didefinisikan sebagai jumlah cost tercatat pada empat kategori ini. Nilai ini bukan estimasi batas kerugian atau tagihan baru.
- Laba sementara = omzet dua kategori estimasi − biaya kedua kategori estimasi. Biaya tidak diketahui dan sengketa tidak dicampur ke laba mana pun. Uang dihitung sebagai integer rupiah dengan pemeriksaan batas penjumlahan. Hanya rasio margin memakai pembagian pecahan.
- Contoh teruji lima kategori pada satu periode menghasilkan total Rp69.000, omzet terverifikasi Rp19.500, biaya terverifikasi Rp18.800, laba terverifikasi Rp700, laba sementara Rp1.500 dan eksposur Rp44.000.
- Dashboard lama tetap memakai route admin.index dan memisahkan indikator operasional dari periode keuangan. Ringkasan operasional untuk transaksi tertahan dan tinjauan dibatasi ke 31 hari terakhir, disertai tautan ke seluruh riwayat. Usia tertua mencakup pending sejak dibuat serta seluruh sukses belum terverifikasi sejak selesai dalam periode yang dipilih. Pending di atas batas merupakan bagian dari jumlah pending.
- Route admin.reconciliation memakai filter yang sama. Antrean memuat empat kategori sukses belum terverifikasi dan kategori terpisah pending di atas batas dari reason above_max_cost. Urutan waktu paling lama lalu ID, 25 baris dengan navigasi sebelumnya/berikutnya. Paginasi berhenti setelah menemukan baris ke-26 pada halaman tujuan. Hanya nilai aman yang diproyeksikan ke tampilan. Tombol detail menggunakan admin.transactions.show yang sudah dilindungi. Kontrol dual-admin tidak berubah. Menutup tinjauan tidak otomatis memverifikasi biaya pemasok.

## Pengujian aktual

Lingkungan Windows, PHP 8.4.12, PHPUnit 11.5.58, SQLite in-memory dan MySQL 8.4.3 InnoDB disposable pada loopback. Salinan aplikasi untuk QA terpisah dari repository. Tabel benchmark dan suite MySQL berada di dua schema berbeda. HTTP provider disimulasikan. Angka antarbaris di bawah saling tumpang tindih.

| Suite | Kasus | Assertion | Hasil |
|---|---:|---:|---|
| SQLite penuh, revisi akhir | 1.285 | 12.300 | 1.243 lulus, 42 dilewati, 0 error/failure |
| SQLite, layanan finansial, dashboard, performa dan sinkronisasi template | 21 | 233 | PASS |
| SQLite, halaman operasional, monitoring, dashboard dan antrean sebelum tambahan uji gabungan | 53 | 580 | PASS |
| SQLite, layanan awal, ExcessCost, DualControl, EvidenceIntegrity dan RefundAuthorization | 130 | 880 | PASS |
| MySQL, layanan awal dan suite keamanan yang sama | 130 | 880 | PASS |
| MySQL, konkurensi transaksi, wallet, TriPay dan dua suite finansial sebelum optimasi terakhir | 60 | 1.050 | PASS |
| MySQL, FinancialReportTest akhir | 10 | 86 | PASS |
| MySQL, layanan, dashboard dan regresi performa akhir | 20 | 232 | PASS |

Semua 42 kasus yang dilewati SQLite cocok berdasarkan kelas dan nama dengan hasil MySQL yang lulus (34 TransactionConcurrencyTest, 6 WalletRaceTest, 2 TripayRaceTest). Semua 11 tes Chrome lulus, termasuk pengujian dashboard dan rekonsiliasi pada lebar 390 dan 1440 piksel. Instance QA MySQL dihentikan setelah pengukuran.

- Uji mencakup bukti positif, konflik dan rantai rusak, marker struktural versus catatan bebas, transkripsi, review SN, callback duplikat, grant yang tidak cocok, laba negatif, waktu WIB, penyebut nol, pengecualian sandbox/deposit/refund, akses admin, GET tanpa mutasi finansial, urutan dan redaksi antrean. Nilai omzet, biaya dan laba lama tetap diuji pada periode hari dan bulan menggunakan finalized_at, dengan created_at berbeda.
- Pengujian awal mengungkap fixture refund yang masih pending. Fixture diperbaiki untuk menjalankan jalur kedaluwarsa yang benar. Satu uji tampilan awal memuat Blade baru saat proses lama masih menggunakan AdminPanel versi sebelumnya. Pengujian ulang dilakukan setelah sinkronisasi. Suite lengkap pertama menemukan ekspektasi KPI lama pada PerformanceRegressionTest dan template publik .env.example yang belum tersalin di QA. Template dilengkapi di QA dan tes diperbarui untuk memakai finalized_at tanpa menaikkan batas kueri.
- PHP lint dan Pint lulus untuk 10 file PHP selain Blade. Tiga template diuji lewat aplikasi. Build Vite, composer validate --strict serta git diff --check lulus. PHP 8.2, MariaDB, PostgreSQL, CI GitHub, staging dan produksi **NOT RUN** dalam milestone ini.

## Kinerja dan keterbatasan

Pengukuran satu kali di MySQL QA, tanpa pemaksaan indeks. Periode 30 hari berisi penjualan sukses sintetis dengan 10% bukti provider terenkripsi dan bertanda tangan, 90% riwayat tanpa bukti, tanpa baris audit komersial. Sampel ini sengaja menguji klasifikasi riwayat lama. Angka tidak mewakili bauran produksi. Sebagian pengukuran bersamaan dengan pengujian lain.

| Beban | Hasil lokal |
|---|---|
| 100.000 penjualan, 10.000 terverifikasi | Ringkasan akhir 10,51 detik, 501 kueri, puncak 40 MiB, antrean pertama 1,77 detik. Iterasi awal 23,11 detik, 1.001 kueri. |
| 500.000 penjualan, 50.000 terverifikasi | Ringkasan akhir 48,40 detik, 2.501 kueri, puncak 72 MiB. Antrean halaman pertama 25 hasil dalam 7,66 detik. Sebelum optimasi terakhir masing-masing 67,17 dan 4,56 detik. |
| Hari ini pada tabel 500.000 baris | Seluruh 16.666 penjualan terpilih memiliki bukti positif. Ringkasan 18,61 detik, 86 kueri. Antrean tanpa hasil 19,92 detik karena harus memeriksa semua kandidat. |

Fixture terpisah PerformanceRegressionTest mencakup 1.000 lalu 100.000 transaksi campuran tanpa jurnal bukti. Dashboard tetap 10 kueri untuk hari ini dan bulan berjalan pada kedua skala. Pada 100.000 baris, waktu SQLite 903 dan 1.111 ms, MySQL 2.758 dan 2.754 ms. Halaman transaksi tetap 3 kueri. Pengujian ini mempertahankan batas lama dan menegaskan omzet serta eksposur penuh meskipun laba terverifikasi nol.

EXPLAIN memilih transactions_status_updated_at_index untuk status dengan filter sisa pada tanggal. Tidak ada indeks khusus finalized_at. Meskipun interval dibatasi, mesin masih dapat memeriksa baris lama untuk status yang sama. UNION ALL terurut pada antrean memakai temporary dan filesort. Pembacaan ulang order memakai primary key, attempt memakai indeks transaksi dan hasil, bukti memakai indeks transaksi dan sequence setelah penyaringan kandidat. Pemeriksaan awal marker menggunakan indeks audit_subject_action agar baris tanpa bukti maupun marker cukup diklasifikasikan sebagai tidak diketahui atau pending. EXPLAIN terhadap audit_logs yang kosong tidak membuktikan performa pada jurnal besar. Pembacaan disusun per 1.000 kandidat untuk ringkasan atau 100 untuk antrean, dengan metadata halaman dalam satu kueri. PDO dapat menyangga ID yang dihasilkan cursor. Halaman dalam tetap memeriksa hasil sebelumnya.

**Risiko utama adalah latensi dan timeout.** Target waktu dari audit awal belum tercapai. Verifikasi MAC dan dekripsi per bukti tidak setara dengan klasifikasi metadata saja. Jangan melemahkan verifikasi untuk mengejar angka tersebut. Ukur ulang pada distribusi bukti dan jurnal representatif. Prioritaskan evaluasi indeks komposit waktu final dan pembuatan di database disposable, paginasi berdasarkan pasangan waktu dan ID, serta proses baca asinkron untuk jendela besar. Setiap perubahan schema atau penyimpanan hasil persisten memerlukan desain dan keputusan terpisah. Tidak ada cache finansial pada M1.

## Commit lokal

- `c8861814e52fe0a3cf13a4b45cc7162327280e1b` feat: classify supplier cost certainty
- `0fb77f5054906d36618419f65ccec89d5ded19ae` feat: separate verified and estimated admin financial KPIs
- `fb895d193b6c88c937f6a92dc2ecfe6453cf5393` feat: add unverified supplier cost review queue
- `fc2525bd83f6b007c872a67bc67f1b92cde0c8e9` test: verify profit isolation across all five cost categories
- `a3a0fada821bb0467667106f1d5b2e3c34b561ae` perf: skip evidence lookups for unmarked legacy orders

Hash commit dokumentasi dapat diperiksa dengan `git log -1 --format="%H %s" -- docs/FINANCIAL_VISIBILITY_M1_IMPLEMENTATION_REPORT.md`.

## Integritas dokumen

Sembilan dokumen lokal yang tidak dilacak tetap di tempatnya. Hash SHA-256 sebelum dan sesudah identik untuk semua berkas di bawah.

| Berkas di docs | SHA-256 awal = akhir |
|---|---|
| `CODEX_REVIEW_REMEDIATION_H1_H4_REPORT.md` | `8FFE8B006B2E322646480056775460C2286F8F46A5E2D34480EF47834AC868DD` |
| `CONSOLIDATED_SECURITY_REMEDIATION_REPORT.md` | `D80608969F2AF626326A006A362E195BB3AC8BD616528EFD4EBC770CEED37917` |
| `FINAL_SECURITY_REMEDIATION_ROUND_2_REPORT.md` | `30DD3114CE27A7833B826B4295801F5CCB7961708B4385ADD23F7E682378B7AA` |
| `GEMINI_NEON_ADVERSARIAL_REVIEW.md` | `AE141BAB02F7772BD990163A7FB270CFCD143A698D19E4FB906A4121AC416F3A` |
| `M1_PRODUCTION_DEPLOYMENT_READINESS.md` | `E3C806D6B7DE5F7791ED51A276F5831C8E00D48737601E5583C2FEE3689B5A37` |
| `M1_PRODUCTION_DEPLOYMENT_RUNBOOK.md` | `7EC30A986FE7DD4AF8084418BFE4364C8D145FEF875964B2C6C8E653E5F42236` |
| `M2_1_IMPLEMENTATION_READINESS.md` | `BE484E3D45DD6052BE7F75F788B5BF3F8B7611E803F1C7140C5321881F94A5E3` |
| `Markdown yang ditempel (1)(20261225-110802).md` | `FCA7AECD648F67586FA213B245EAA0FB8716AB8626AFF4F7DECAA788787E4890` |
| `PHASE_1_2_CI_TRANSACTION_HARDENING_REPORT.md` | `054EF337B2EB9F60699767AEA3CA8D45B775F3401EAB101761C7AB2E2083BECC` |
| `PRD-v2.md` | `FB9B6061B22309602917930FB6A059F03D6150A0923180F9530B7018DB02505D` |
| `PRD-v3-flow.md` | `12BAFEB6C596DE54BA322FED1BE3D2759C1478B96C07240310740B0551F0FA61` |
| `PRD-v4-lanjutan.md` | `C96B7252AE379638E1562997A9F3BA21400C3B367E2F65F8BCF1B0ED5410CEC9` |
| `PRD.md` | `904A74D9062856F4F8E36DE4002C3378B8FB18EAFB2AB02289605B04060FD6A5` |
| `PRODUCTION_LAUNCH_READINESS_AUDIT.md` | `DECACDBB74DB48CAFA143D3E94774498F4C33AAABB7CAF080F3EB6D5A3894363` |
| `ROUND_3_1_1_LOW_FINDINGS_HARDENING_REPORT.md` | `C94F1B7AA5E753336769BFBAD020C8B41E4C312714706E031C8647D1578B3FB1` |
| `ROUND_3_1_PRODUCTION_HARDENING_REPORT.md` | `24A164E7616A09F0177340D76AC62E8CE5D03A16CE53EAD44363D90DDDD8BFF1` |
| `ROUND_3_SECURITY_REMEDIATION_REPORT.md` | `B7CB6D6ED2E22981422ACE409F5AE09349308A1B756B0ED5CED33D8CBF177383` |
| `SAKUSTOK_FULL_PRODUCTION_READINESS_AUDIT.md` | `7C36B699989E141C8C1F54A8A9B011D0D351F1F128EEC6DDD13B9B056EDA109E` |
