<?php

namespace App\Services\Suppliers;

interface SupplierDriver
{
    /** Pemesanan dan pengecekan ulang menggunakan payload yang identik. */
    public function transact(array $request): array;

    public function pricelist(): array;

    public function balance(): ?int;
}
