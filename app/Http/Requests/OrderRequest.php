<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Support\ProductInputProfile;
use Illuminate\Foundation\Http\FormRequest;

class OrderRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = ProductInputProfile::forProduct($this->resolveProduct());

        return [
            'ref_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,100}\z/'],
            'sku' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'destination' => ['required', 'string', 'regex:'.$rules['destination']['regex']],
            'zone' => ['nullable', 'string', 'regex:'.$rules['zone']['regex']],
            'confirm_level_loss' => ['sometimes', 'boolean'],
            'max_price' => [$this->is('api/*') ? 'sometimes' : 'required', 'integer', 'min:1', 'max:10000000000'],
        ];
    }

    private function resolveProduct(): ?Product
    {
        $sku = $this->input('sku');
        if (! is_string($sku) || ! preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sku)) {
            return null;
        }

        return Product::with('category:id,type')
            ->select(['id', 'category_id', 'sku', 'brand', 'needs_zone', 'input_profile', 'zone_profile', 'zone_label'])
            ->where('sku', $sku)
            ->first();
    }

    public function messages(): array
    {
        return ['required' => 'Lengkapi data pesanan.', 'regex' => 'Periksa format :attribute.', 'string' => 'Gunakan teks untuk :attribute.'];
    }
}
