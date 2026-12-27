<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportOfferRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'target' => ['required', 'in:new,existing'],
            'version' => ['required', 'integer', 'min:1'],
            'existing_sku' => ['exclude_unless:target,existing', 'required', 'string', 'alpha_dash:ascii', 'max:64'],
            'equivalent' => ['exclude_unless:target,existing', 'sometimes', 'boolean'],
            'sku' => ['exclude_unless:target,new', 'required', 'string', 'alpha_dash:ascii', 'max:64', 'unique:products,sku'],
            'name' => ['exclude_unless:target,new', 'required', 'string', 'max:120'],
            'brand' => ['exclude_unless:target,new', 'required', 'string', 'max:100'],
            'category_id' => ['exclude_unless:target,new', 'required', 'integer', Rule::exists('categories', 'id')->whereNot('type', 'sandbox')],
            'needs_zone' => ['exclude_unless:target,new', 'required', 'boolean'],
            'margin' => ['exclude_unless:target,new', 'required', 'integer', 'between:0,1000000000'],
            'password' => ['required', 'current_password'],
        ];
    }

    public function messages(): array
    {
        return [
            'password.*' => 'Konfirmasi kata sandi admin yang benar.', 'sku.unique' => 'SKU sudah digunakan. Pilih opsi seller tambahan untuk produk yang sama.',
            'category_id.*' => 'Pilih kategori internal yang valid.', 'margin.*' => 'Margin harus berupa rupiah bulat dan tidak negatif.',
            'required' => 'Lengkapi data pemetaan.', 'alpha_dash' => 'Kode hanya boleh berisi huruf, angka, tanda hubung, atau garis bawah.',
        ];
    }
}
