<?php

namespace App\Http\Controllers;

use App\Support\Seo;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SitemapController
{
    /**
     * Sitemap dinamis untuk halaman publik saja: beranda, halaman Company, katalog
     * publik, dan /docs. Panel member, admin, integrasi, profil, dan API tidak pernah dimasukkan.
     */
    public function __invoke(): Response
    {
        $catalog = $this->latest(DB::table('products')->max('updated_at'));
        $testimonials = $this->latest(DB::table('testimonials')->where('published', true)->max('updated_at'));
        // Katalog dan testimoni berubah tanpa deploy; halaman lain mengikuti konten terbaru.
        $content = $this->newest([$catalog, $testimonials]) ?? now();

        $pages = [['loc' => Seo::url('/'), 'lastmod' => $content]];
        foreach (array_keys(Seo::companyPages()) as $page) {
            $pages[] = ['loc' => Seo::url($page), 'lastmod' => match ($page) {
                'produk' => $catalog ?? $content,
                'testimoni' => $testimonials ?? $content,
                default => $content,
            }];
        }
        $pages[] = ['loc' => Seo::url('docs'), 'lastmod' => $content];
        if ($catalog !== null) {
            // Halaman katalog hanya dimasukkan bila ada produk aktif, agar sitemap tidak memuat 404.
            $public = app(\App\Services\CompanyService::class);
            $pages[] = ['loc' => Seo::url('katalog'), 'lastmod' => $catalog];
            foreach (array_keys($public->categoryIndex()) as $slug) {
                $category = $public->category($slug);
                if ($category === null) {
                    continue;
                }
                $pages[] = ['loc' => Seo::url('katalog/'.$slug), 'lastmod' => $catalog];
                foreach ($category['brands'] as $row) {
                    $pages[] = ['loc' => Seo::url('katalog/'.$slug.'/'.Seo::slug($row->brand)), 'lastmod' => $catalog];
                }
            }
        }

        $urls = '';
        foreach ($pages as $page) {
            $urls .= '    <url>'.PHP_EOL
                .'        <loc>'.htmlspecialchars($page['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'</loc>'.PHP_EOL
                .'        <lastmod>'.$page['lastmod']->toAtomString().'</lastmod>'.PHP_EOL
                .'    </url>'.PHP_EOL;
        }

        return response('<?xml version="1.0" encoding="UTF-8"?>'.PHP_EOL
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.PHP_EOL
            .$urls.'</urlset>'.PHP_EOL, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function latest(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value) : null;
    }

    /** @param  list<?Carbon>  $dates */
    private function newest(array $dates): ?Carbon
    {
        $dates = array_filter($dates);
        usort($dates, fn (Carbon $a, Carbon $b) => $b->getTimestamp() <=> $a->getTimestamp());

        return $dates[0] ?? null;
    }
}
