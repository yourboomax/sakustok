<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class RemoveMarkupRequest extends FormRequest
{
    protected $redirectRoute = 'admin.pricing.index';

    public function rules(): array
    {
        return ['brand' => ['required', 'string', 'max:100'], 'password' => ['required', 'current_password']];
    }

    public function messages(): array
    {
        return ['brand.*' => 'Pilih merek dari daftar.', 'password.*' => 'Kata sandi admin tidak sesuai.'];
    }
}
