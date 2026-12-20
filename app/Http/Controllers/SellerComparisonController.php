<?php

namespace App\Http\Controllers;

use App\Services\SellerComparison;
use Illuminate\Http\Request;

class SellerComparisonController
{
    public function __invoke(Request $request, SellerComparison $comparison, ?int $id = null)
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,inactive,disturbed',
            'page' => 'sometimes|integer|min:1|max:1000000',
            'pilih' => 'sometimes|string|in:'.implode(',', array_keys(SellerComparison::OPTIONS)),
        ]);
        if ($id === null) {
            return view('admin.seller-list', ['products' => $comparison->catalog($filters)]);
        }

        return view('admin.seller-detail', $comparison->detail($id, $filters['pilih'] ?? 'biaya'));
    }
}
