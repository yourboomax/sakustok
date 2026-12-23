<?php

namespace App\Http\Controllers;

use App\Actions\SupplierCatalog;
use App\Http\Requests\Admin\ImportAllOffersRequest;
use App\Http\Requests\Admin\ImportOfferRequest;
use App\Http\Requests\Admin\OffersRequest;
use App\Services\AdminOperations;
use App\Services\CatalogSyncService;
use App\Services\ImportAllCatalogOffers;
use App\Services\ImportCatalogOffer;
use App\Services\LegacyCategoryReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierCatalogController
{
    public function index(OffersRequest $request, SupplierCatalog $catalog): View
    {
        return view('admin.catalog', $catalog->index($request->validated()));
    }

    public function review(Request $request, LegacyCategoryReview $review): View
    {
        $input = $request->validate(['sku' => ['nullable', 'string', 'max:64']]);

        return view('admin.category-review', ['rows' => $review->preview($request->user(), $input['sku'] ?? null)]);
    }

    public function hold(Request $request, int $product, LegacyCategoryReview $review): RedirectResponse
    {
        $input = $request->validate([
            'offer_id' => ['required', 'integer', 'min:1'],
            'token' => ['required', 'string', 'size:64'],
            'sku' => ['required', 'string', 'max:64'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'verified' => ['accepted'],
            'password' => ['required', 'current_password'],
        ]);
        $review->hold($request->user(), $product, $input);

        return redirect()->route('admin.products.show', $product)->with('notice', 'Produk nonaktif dan terkunci. Periksa kategori dan format tujuan sebelum mengaktifkan.');
    }

    public function sync(Request $request, CatalogSyncService $sync): RedirectResponse
    {
        $summary = $sync->run($request->user());

        return redirect()->route('admin.catalog.index')->with('notice', "Sinkronisasi selesai. {$summary['received']} penawaran diterima, {$summary['mapped']} terpetakan, {$summary['repriced']} harga jual berubah.");
    }

    public function importAll(ImportAllOffersRequest $request, ImportAllCatalogOffers $service): RedirectResponse
    {
        $result = $service->import($request->user(), (int) $request->validated('margin'));
        $notice = "{$result['created']} produk diimpor ({$result['curated']} aktif, {$result['pending_curation']} menunggu kurasi). {$result['skipped']} kode dilewati.";

        return redirect()->route('admin.catalog.index')->with('notice', $notice);
    }

    public function show(int $offer, SupplierCatalog $catalog, AdminOperations $operations): View
    {
        return view('admin.offer', $catalog->detail($offer, $operations));
    }

    public function store(ImportOfferRequest $request, int $offer, ImportCatalogOffer $service): RedirectResponse
    {
        $product = $service->import($request->user(), $offer, $request->safe()->except('password'));

        return redirect()->route('admin.products.show', $product)->with('notice', 'Pemetaan disimpan. Periksa harga, zona, dan status produk sebelum menjual.');
    }
}
