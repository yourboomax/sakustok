<?php

namespace App\Support;

/**
 * Metadata SEO publik dan data terstruktur schema.org.
 *
 * URL selalu dibangun dari config('app.url') agar canonical, Open Graph, dan
 * sitemap tidak bergantung pada header Host permintaan.
 */
class Seo
{
    public const SITE_NAME = 'SakuStok H2H';

    /**
     * Judul dan deskripsi unik per halaman Company. Deskripsi menjelaskan isi
     * halaman itu sendiri, bukan salinan beranda.
     *
     * @return array<string, array{title: string, description: string}>
     */
    public static function companyPages(): array
    {
        return [
            'tentang' => [
                'title' => 'Tentang SakuStok',
                'description' => 'SakuStok menyediakan pulsa, paket data, token PLN, voucher, dan top up game untuk konter, server pulsa, dan toko online dalam satu akun deposit.',
            ],
            'produk' => [
                'title' => 'Produk dan Layanan',
                'description' => 'Daftar operator, game, dan biller di SakuStok: top up game, pulsa, paket data, token PLN, voucher, serta TV dan streaming untuk reseller.',
            ],
            'faq' => [
                'title' => 'Pertanyaan Umum',
                'description' => 'Jawaban tentang harga Basic dan Spesial, API key, deposit, status pending, dan pengembalian saldo di SakuStok.',
            ],
            'kontak' => [
                'title' => 'Hubungi Kami',
                'description' => 'Hubungi tim SakuStok untuk kendala transaksi, tagihan deposit, atau integrasi API. Sertakan referensi pesanan agar dapat langsung diperiksa.',
            ],
            'testimoni' => [
                'title' => 'Ulasan Reseller',
                'description' => 'Ulasan dari reseller yang menjual pulsa, PPOB, dan top up game lewat web atau API H2H SakuStok.',
            ],
            'ketentuan' => [
                'title' => 'Ketentuan Layanan',
                'description' => 'Ketentuan layanan SakuStok H2H: aturan akun dan akses, pembelian dan saldo, deposit, serta cara mengajukan pengaduan.',
            ],
            'privasi' => [
                'title' => 'Kebijakan Privasi',
                'description' => 'Kebijakan privasi SakuStok H2H: data yang digunakan, pesan dan publikasi, serta cara meminta koreksi atau berhenti berlangganan.',
            ],
        ];
    }

    /** @return array{title: string, description: string} */
    public static function companyPage(string $page): array
    {
        return self::companyPages()[$page] ?? throw new \InvalidArgumentException("Halaman Company tidak dikenal: {$page}");
    }

    /** @return array{title: string, description: string} */
    public static function docs(): array
    {
        return [
            'title' => 'Dokumentasi API H2H',
            'description' => 'Dokumentasi API H2H SakuStok: autentikasi HMAC-SHA256, daftar harga, transaksi, cek status, callback, riwayat mutasi, dan sinkron katalog.',
        ];
    }

    public static function url(string $path = '/'): string
    {
        $base = rtrim((string) config('app.url'), '/');
        $path = '/'.ltrim($path, '/');

        return $path === '/' ? $base.'/' : $base.$path;
    }

    /** Nama dengan tanda baca atau lebih dari 40 karakter tetap memiliki tautan unik. */
    public static function slug(string $value): string
    {
        $normalized = mb_strtolower($value);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $normalized), '-');
        if ($slug !== '' && strlen($slug) <= 40 && str_replace('-', ' ', $slug) === $normalized) {
            return $slug;
        }

        $prefix = $slug === '' ? 'merek' : rtrim(substr($slug, 0, 30), '-');

        return $prefix.'--'.substr(hash('sha256', $normalized), 0, 8);
    }

    /**
     * Judul dan deskripsi halaman katalog publik. Deskripsi menyebut isi halaman saja,
     * tanpa harga atau janji ketersediaan.
     *
     * @return array{title: string, description: string}
     */
    public static function catalogIndex(): array
    {
        return [
            'title' => 'Katalog Produk',
            'description' => 'Katalog SakuStok menurut kategori: top up game, pulsa, paket data, token PLN, voucher, serta TV dan streaming. Pilih kategori untuk melihat nominalnya.',
        ];
    }

    /** @return array{title: string, description: string} */
    public static function catalogCategory(string $name): array
    {
        return [
            'title' => $name.' untuk Reseller',
            'description' => $name.' di SakuStok H2H. Pilih operator, game, atau layanan untuk melihat nominal yang tersedia. Harga reseller tampil setelah masuk.',
        ];
    }

    /** @return array{title: string, description: string} */
    public static function catalogBrand(string $brand, string $category): array
    {
        return [
            'title' => $brand.' – '.$category,
            'description' => 'Daftar nominal '.$brand.' kategori '.$category.' untuk reseller. Pesan lewat web atau API H2H SakuStok. Harga reseller tampil setelah masuk.',
        ];
    }

    /**
     * @param  list<array{name: string, url: string}>  $trail
     * @return array<string, mixed>
     */
    public static function itemList(array $items): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'itemListElement' => array_values(array_map(fn (array $item, int $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'url' => $item['url'],
            ], $items, array_keys($items))),
        ];
    }

    public static function pageTitle(string $title): string
    {
        return $title.' – '.self::SITE_NAME;
    }

    /** @return array<string, mixed> */
    public static function organization(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            '@id' => self::url('/').'#organization',
            'name' => self::SITE_NAME,
            'url' => self::url('/'),
            'logo' => self::url('images/sakustok/sakustok-h2h.svg'),
        ];
    }

    /** @return array<string, mixed> */
    public static function website(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            '@id' => self::url('/').'#website',
            'name' => self::SITE_NAME,
            'url' => self::url('/'),
            'inLanguage' => 'id-ID',
            'publisher' => ['@id' => self::url('/').'#organization'],
        ];
    }

    /**
     * @param  list<array{name: string, url: string}>  $trail
     * @return array<string, mixed>
     */
    public static function breadcrumb(array $trail): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_values(array_map(fn (array $item, int $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['name'],
                'item' => $item['url'],
            ], $trail, array_keys($trail))),
        ];
    }

    /**
     * @param  array<string, string>  $items  Pertanyaan => jawaban yang benar-benar dirender.
     * @return array<string, mixed>
     */
    public static function faqPage(array $items): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_values(array_map(fn (string $answer, string $question) => [
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
            ], $items, array_keys($items))),
        ];
    }
}
