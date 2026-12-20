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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierCatalogController
{
    public function index(OffersRequest $request, SupplierCatalog $catalog): View
    {
        return view('admin.catalog', $catalog->index($request->validated()));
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
