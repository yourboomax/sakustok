<?php

namespace App\Http\Requests\Admin;

use App\Services\H2hPricing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class BrandMarkupRequest extends FormRequest
{
    protected $redirectRoute = 'admin.pricing.index';

    public function rules(): array
    {
        $percent = ['required', 'string', 'max:6', 'regex:/\A(?:[0-9]{1,2}(?:[.,][0-9]{1,2})?|100(?:[.,]0{1,2})?)\z/D'];

        return [
            'brand' => ['required', 'string', 'max:100'],
            'basic' => $percent,
            'special' => $percent,
            'password' => $this->routeIs('admin.pricing.preview') ? ['exclude'] : ['required', 'current_password'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty() && H2hPricing::points($this->input('special')) > H2hPricing::points($this->input('basic'))) {
                $validator->errors()->add('special', 'Margin Spesial tidak boleh lebih tinggi dari Basic.');
            }
        }];
    }

    public function messages(): array
    {
        return ['basic.*' => 'Masukkan 0 sampai 100 persen, maksimal dua desimal.', 'special.*' => 'Masukkan 0 sampai 100 persen, maksimal dua desimal.', 'brand.*' => 'Pilih merek dari katalog.', 'password.*' => 'Kata sandi admin tidak sesuai.'];
    }
}
