<?php

namespace App\Http\Requests\Admin;

use App\Services\CatalogSyncService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportAllOffersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'margin' => ['required', 'integer', 'between:0,1000000000'],
            'source' => ['sometimes', Rule::in(CatalogSyncService::sources())],
            'password' => ['required', 'current_password'],
        ];
    }

    public function messages(): array
    {
        return ['margin.*' => 'Isi margin dalam rupiah (angka bulat).', 'password.*' => 'Kata sandi admin tidak sesuai.'];
    }
}
