<?php

namespace App\Http\Requests\Admin;

class RemoveMarkupRequest extends CatalogChangeRequest
{
    protected $redirectRoute = 'admin.pricing.index';

    public function rules(): array
    {
        return ['brand' => ['required', 'string', 'max:100'], 'password' => $this->passwordRules()];
    }

    public function messages(): array
    {
        return ['brand.*' => 'Pilih merek dari daftar.', 'password.*' => 'Kata sandi admin tidak sesuai.'];
    }
}
