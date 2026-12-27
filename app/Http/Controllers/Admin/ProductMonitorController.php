<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ProductMonitor;
use App\Http\Requests\Admin\ProductMonitorRequest;
use Illuminate\View\View;

class ProductMonitorController
{
    public function __invoke(ProductMonitorRequest $request, ProductMonitor $monitor): View
    {
        $filters = $request->safe()->except('page');
        // Merek dapat memuat garis miring, jadi rincian dibuka lewat parameter, bukan bagian dari path.
        if (filled($filters['brand'] ?? null)) {
            return view('admin.product-monitor-brand', $monitor->brand($filters['category'] ?? 'none', $filters['brand']));
        }

        return view('admin.product-monitor', $monitor->index($filters));
    }
}
