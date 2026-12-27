<?php

namespace App\Http\Requests\Admin;

use App\Services\CatalogSyncService;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SellerRequest extends FormRequest
{
    public function rules(): array
    {
        // Nama, modal dan status VIP atau Omnisaku mengikuti katalog, jadi formulirnya tidak mengirim kolom itu.
        $manual = in_array($this->route('seller')?->supplier, SupplierRegistry::TRACKED, true) ? 'exclude' : 'required';

        return [
            'buyer_sku_code' => [$this->route('seller') ? 'prohibited' : 'required', 'string', 'regex:/\A[a-zA-Z0-9_-]{1,64}\z/', Rule::unique('supplier_products')->where('supplier', CatalogSyncService::source())],
            'seller_name' => [$manual, 'string', 'max:100'],
            'priority' => ['required', 'integer', 'between:1,9999', Rule::unique('supplier_products', 'priority')->where('product_id', $this->route('product')->id)->ignore($this->route('seller'))],
            'cost' => [$manual, 'integer', 'between:1,1000000000'],
            'is_active' => [$manual, 'boolean'], 'is_blocked' => ['required', 'boolean'],
            'password' => ['required', 'current_password'],
        ];
    }

    public function messages(): array
    {
        return [
            'password.*' => 'Konfirmasi kata sandi admin yang benar.',
            'priority.unique' => 'Prioritas sudah digunakan seller lain untuk SKU ini.',
            'buyer_sku_code.unique' => 'Kode pembeli ini sudah dipetakan.',
        ];
    }
}
