# Pemeriksaan margin katalog

Gunakan akses hanya-baca pada salinan laporan yang disetujui. Cocokkan margin dengan kebijakan SKU, tingkat harga dan status kunci. Nol atau satu rupiah dapat disengaja. Jangan mengubah harga secara massal atau menjalankan impor untuk pemeriksaan.

    SELECT p.sku, p.locked, pp.tier, pp.min_margin, pp.price
    FROM products p JOIN product_prices pp ON pp.product_id = p.id
    WHERE pp.min_margin IN (0, 1)
    ORDER BY p.sku, pp.tier;
