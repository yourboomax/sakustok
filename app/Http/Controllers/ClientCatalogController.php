<?php

namespace App\Http\Controllers;

use App\Services\CatalogService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientCatalogController
{
    public function download(Request $request): BinaryFileResponse
    {
        abort_if($request->user()->isFrozen(), 403);

        return response()->download(resource_path('client/sakustok-sync.php'), 'sakustok-sync.php', [
            'Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function csv(Request $request, CatalogService $catalog): StreamedResponse
    {
        abort_if($request->user()->isFrozen(), 403);
        $products = $catalog->lazy('production', ['special' => $request->user()->isSpecial()]);

        return response()->streamDownload(function () use ($products) {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['sku', 'name', 'brand', 'category', 'needs_zone', 'price', 'status', 'region', 'nominal_base', 'nominal_bonus', 'nominal_unit', 'price_unit', 'min_qty', 'max_qty', 'extra_data', 'service'], ',', '"', '');
            foreach ($products as $product) {
                $row = [$product['sku'], $product['name'], $product['brand'], $product['category'], (int) $product['needs_zone'], $product['price'], $product['status'], $product['region'],
                    $product['nominal']['base'] ?? null, $product['nominal']['bonus'] ?? null, $product['nominal']['unit'] ?? null,
                    $product['price_unit'] ?? 'per_order', $product['min_qty'] ?? null, $product['max_qty'] ?? null, $product['extra_data']['type'] ?? null, $product['service'] ?? null];
                // Jangan biarkan spreadsheet menafsirkan metadata produk sebagai formula.
                $safe = array_map(fn ($field) => is_string($field) && preg_match('/^\s*[=+@-]/u', $field) ? "'".$field : $field, $row);
                fputcsv($stream, $safe, ',', '"', '');
            }
            fclose($stream);
        }, 'sakustok-produk.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
