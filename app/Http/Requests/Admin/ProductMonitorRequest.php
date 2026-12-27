<?php

namespace App\Http\Requests\Admin;

use App\Actions\MemberPanel;
use App\Actions\ProductMonitor;
use App\Services\CatalogSyncService;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductMonitorRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', Rule::in([...array_keys(MemberPanel::CATEGORIES), 'none'])],
            'state' => ['nullable', Rule::in(array_keys(ProductMonitor::STATES))],
            'source' => ['nullable', Rule::in([CatalogSyncService::source(), ...SupplierRegistry::TRACKED])],
            'brand' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'between:1,100000'],
        ];
    }
}
