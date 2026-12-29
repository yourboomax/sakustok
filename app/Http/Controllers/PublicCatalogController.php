<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicCatalogRequest;
use App\Services\CompanyService;
use App\Services\MemberServices;
use App\Support\GameRegion;
use App\Support\Seo;
use App\Support\ServiceBrand;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Katalog publik tanpa harga. Daftar brand diambil dari CompanyService, yang
 * hanya memuat produk aktif dengan seller aktif dan harga di atas modal+margin.
 */
class PublicCatalogController extends Controller
{
    public function prices(PublicCatalogRequest $request, CompanyService $company): View|RedirectResponse
    {
        if ($request->user()) {
            return redirect()->route('prices.index', $request->safe()->except('page'));
        }

        return view('prices', [...$company->publicData(), ...$company->priceDirectory($request->validated())]);
    }

    public function index(CompanyService $company): View
    {
        $categories = $company->categoryIndex();

        return view('catalog', [
            'heading' => 'Katalog produk',
            'lead' => $categories
                ? number_format(array_sum(array_column($categories, 'total')), 0, ',', '.').' produk aktif untuk kebutuhan pribadi atau dijual kembali.'
                : null,
            'seo' => Seo::catalogIndex(),
            'canonical' => Seo::url('katalog'),
            'trail' => [['name' => 'Beranda', 'url' => Seo::url('/')], ['name' => 'Katalog', 'url' => Seo::url('katalog')]],
            'categories' => $categories,
        ]);
    }

    public function category(string $category, CompanyService $company): View
    {
        $found = $company->category($category, byRegion: true);
        abort_if($found === null, 404);

        return view('catalog', [
            'heading' => $found['name'],
            'lead' => number_format($found['brands']->sum('total'), 0, ',', '.').($found['type'] === 'social' ? ' layanan. Pilih platform untuk melihat jenis layanan dan batas jumlah pesanan.' : ' produk aktif. Pilih layanan untuk melihat nominalnya.'),
            'seo' => Seo::catalogCategory($found['name']),
            'canonical' => Seo::url('katalog/'.$found['slug']),
            'trail' => [
                ['name' => 'Beranda', 'url' => Seo::url('/')],
                ['name' => 'Katalog', 'url' => Seo::url('katalog')],
                ['name' => $found['name'], 'url' => Seo::url('katalog/'.$found['slug'])],
            ],
            'brands' => $found['brands']->sortBy(fn ($row) => ServiceBrand::order($row->brand, $found['type']))->map(fn ($row) => [
                'name' => ServiceBrand::label($row->brand).($row->region ? ' · '.GameRegion::label($row->region, $row->brand) : ''),
                'brand' => $row->brand, 'region' => $row->region, 'total' => (int) $row->total,
                'url' => Seo::url('katalog/'.$found['slug'].'/'.Seo::slug($row->brand)).($row->region ? '?region='.rawurlencode($row->region) : ''),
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
        $kinds = $company->brandKinds($found['slug'], $found['brand'], $region);
        $kind = in_array($request->validated('jenis_paket'), $kinds, true) ? $request->validated('jenis_paket') : null;
        $services = $company->brandServices($found['slug'], $found['brand']);
        $service = isset($services[$request->validated('tipe') ?? '']) ? $request->validated('tipe') : null;
        $search = $request->validated('q', '');

        $categoryUrl = Seo::url('katalog/'.$found['slug']);
        $brandUrl = $categoryUrl.'/'.Seo::slug($found['brand']);

        return view('catalog', [
            'heading' => $label,
            'lead' => $found['name'].' · '.number_format($found['total'], 0, ',', '.').' produk aktif. Harga reseller tampil setelah masuk.',
            'seo' => Seo::catalogBrand($label, $found['name']),
            'canonical' => $brandUrl,
            'trail' => [
                ['name' => 'Beranda', 'url' => Seo::url('/')],
                ['name' => 'Katalog', 'url' => Seo::url('katalog')],
                ['name' => $found['name'], 'url' => $categoryUrl],
                ['name' => $label, 'url' => $brandUrl],
            ],
            'products' => $company->brandProducts($found['slug'], $found['brand'], $region, $kind, $search, $service),
            'services' => $services, 'service' => $service,
            'kinds' => $kinds, 'kind' => $kind, 'search' => $search,
            'regions' => $regions, 'region' => $region,
            'brand' => ['key' => $found['brand'], 'type' => $found['type'], 'filter' => MemberServices::priceFilter($found['type'], $found['slug']), 'url' => $brandUrl],
        ]);
    }
}
