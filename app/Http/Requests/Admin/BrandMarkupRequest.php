<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class BrandMarkupRequest extends FormRequest
{
    public function rules(): array
    {
        $percent = ['required', 'string', 'max:6', 'regex:/\A(?:[0-9]{1,2}(?:[.,][0-9]{1,2})?|100(?:[.,]0{1,2})?)\z/D'];

        return [
            'brand' => ['required', 'string', 'max:100'],
            'basic' => $percent,
            'special' => $percent,
            'password' => ['required', 'current_password'],
        ];
    }

    public function messages(): array
    {
        return ['basic.*' => 'Masukkan 0 sampai 100 persen, maksimal dua desimal.', 'special.*' => 'Masukkan 0 sampai 100 persen, maksimal dua desimal.', 'brand.*' => 'Pilih merek dari katalog.'];
    }
}
