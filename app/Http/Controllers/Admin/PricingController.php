<?php

namespace App\Http\Controllers\Admin;

use App\Actions\MarginPanel;
use App\Http\Requests\Admin\BrandMarkupRequest;
use App\Http\Requests\Admin\RemoveMarkupRequest;
use App\Jobs\ApplyMargin;
use App\Services\H2hPricing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PricingController
{
    public function __construct(private MarginPanel $panel, private H2hPricing $pricing) {}

    public function index(Request $request): View
    {
        return view('admin.margin', $this->panel->index(['brand' => is_string($request->query('brand')) ? $request->query('brand') : '']));
    }

    public function preview(BrandMarkupRequest $request): View
    {
        return view('admin.margin', $this->panel->index($request->validated(), preview: true));
    }

    public function store(BrandMarkupRequest $request): RedirectResponse
    {
        $brand = $request->validated('brand');
        $this->pricing->configure($request->user(), $brand, $request->validated('basic'), $request->validated('special'));
        ApplyMargin::dispatch($brand);

        return redirect()->route('admin.pricing.index')->with('notice', 'Margin disimpan. Harga produk sedang diperbarui.');
    }

    public function destroy(RemoveMarkupRequest $request): RedirectResponse
    {
        $brand = $request->validated('brand');
        $this->pricing->remove($request->user(), $brand);
        ApplyMargin::dispatch($brand);

        return redirect()->route('admin.pricing.index')->with('notice', 'Margin khusus dihapus. Merek ini kembali memakai margin semua produk.');
    }
}
