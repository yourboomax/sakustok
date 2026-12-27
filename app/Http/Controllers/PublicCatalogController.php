<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicCatalogRequest;
use App\Services\CompanyService;
use App\Support\Seo;
use App\Support\ServiceBrand;
use Illuminate\View\View;

/**
 * Katalog publik tanpa harga. Daftar brand diambil dari CompanyService, yang
 * hanya memuat produk aktif dengan seller aktif dan harga di atas modal+margin.
 */
class PublicCatalogController extends Controller
{
    public function index(CompanyService $company): View
    {
        return view('catalog', [
            'heading' => 'Katalog produk digital',
            'seo' => Seo::catalogIndex(),
            'canonical' => Seo::url('katalog'),
            'trail' => [['name' => 'Beranda', 'url' => Seo::url('/')], ['name' => 'Katalog', 'url' => Seo::url('katalog')]],
            'categories' => $company->categoryIndex(),
        ]);
    }

    public function category(string $category, CompanyService $company): View
    {
        $found = $company->category($category);
        abort_if($found === null, 404);

        return view('catalog', [
            'heading' => 'Produk '.$found['name'],
            'seo' => Seo::catalogCategory($found['name']),
            'canonical' => Seo::url('katalog/'.$found['slug']),
            'trail' => [
                ['name' => 'Beranda', 'url' => Seo::url('/')],
                ['name' => 'Katalog', 'url' => Seo::url('katalog')],
                ['name' => $found['name'], 'url' => Seo::url('katalog/'.$found['slug'])],
            ],
            'brands' => $found['brands']->sortBy(fn ($row) => ServiceBrand::order($row->brand))->map(fn ($row) => [
                'name' => ServiceBrand::label($row->brand), 'brand' => $row->brand, 'slug' => Seo::slug($row->brand), 'total' => (int) $row->total,
                'url' => Seo::url('katalog/'.$found['slug'].'/'.Seo::slug($row->brand)),
            ])->values(),
            'category' => $found,
        ]);
    }

    public function brand(PublicCatalogRequest $request, string $category, string $brand, CompanyService $company): View
    {
        $found = $company->brand($category, $brand);
        abort_if($found === null, 404);
        $regions = $company->brandRegions($found['slug'], $found['brand']);
        $region = isset($regions[$request->validated('region') ?? '']) ? $request->validated('region') : array_key_first($regions);
        $label = ServiceBrand::label($found['brand']);

        $categoryUrl = Seo::url('katalog/'.$found['slug']);
        $brandUrl = $categoryUrl.'/'.Seo::slug($found['brand']);

        return view('catalog', [
            'heading' => $label,
            'seo' => Seo::catalogBrand($label, $found['name']),
            'canonical' => $brandUrl,
            'trail' => [
                ['name' => 'Beranda', 'url' => Seo::url('/')],
                ['name' => 'Katalog', 'url' => Seo::url('katalog')],
                ['name' => $found['name'], 'url' => $categoryUrl],
                ['name' => $label, 'url' => $brandUrl],
            ],
            'products' => $company->brandProducts($found['slug'], $found['brand'], $region),
            'regions' => $regions, 'region' => $region,
            'brand' => ['name' => $label, 'key' => $found['brand'], 'total' => $found['total'], 'category' => $found['name'], 'type' => $found['type'], 'url' => $brandUrl],
        ]);
    }
}
