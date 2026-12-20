<?php

namespace App\Http\Requests\Member;

use App\Actions\MemberPanel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CatalogFilterRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'layanan' => ['nullable', Rule::in(array_keys(MemberPanel::CATEGORIES))],
            'kategori' => ['nullable', Rule::in(array_keys(MemberPanel::CATEGORIES))],
            'sku' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'brand' => ['nullable', 'string', 'max:100'],
            'favorit' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:64'],
            'type' => ['nullable', Rule::in(['deposit', 'purchase', 'refund', 'adjustment'])],
            'periode' => ['nullable', Rule::in(array_keys(MemberPanel::PERIODS))],
        ];
    }
}
