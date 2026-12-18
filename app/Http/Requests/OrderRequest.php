<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OrderRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'ref_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,100}\z/'],
            'sku' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'destination' => ['required', 'string', 'regex:/\A[0-9]{3,32}\z/'],
            'zone' => ['nullable', 'string', 'regex:/\A[0-9]{1,12}\z/'],
            'max_price' => [$this->is('api/*') ? 'sometimes' : 'required', 'integer', 'min:1', 'max:10000000000'],
        ];
    }

    public function messages(): array
    {
        return ['required' => 'Lengkapi data pesanan.', 'regex' => 'Periksa format :attribute.', 'string' => 'Gunakan teks untuk :attribute.'];
    }
}
