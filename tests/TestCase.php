<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Jumlah produk yang tampil di katalog publik untuk satu layanan (brand). */
    protected function publicCatalogTotal(string $brand): int
    {
        $catalog = $this->get('/produk')->assertOk()->viewData('catalog');

        return (int) collect($catalog)->flatten(1)->firstWhere('brand', $brand)?->total;
    }
}
