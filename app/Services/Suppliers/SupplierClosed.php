<?php

namespace App\Services\Suppliers;

use App\Services\H2hException;

/** Pemasok sendiri menyatakan jalurnya ditutup. Berbeda dari koneksi putus, pesanan baru berhenti saat itu juga. */
final class SupplierClosed extends H2hException {}
