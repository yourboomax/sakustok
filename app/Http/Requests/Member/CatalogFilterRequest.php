<?php

namespace App\Http\Requests\Member;

use App\Actions\MemberPanel;
use App\Models\BalanceMutation;
use App\Services\MemberInsights;
use App\Services\MemberServices;
use App\Support\GameRegion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CatalogFilterRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'grup' => ['nullable', Rule::in(array_keys(MemberInsights::GROUPS))],
            'jenis' => ['nullable', Rule::in(array_keys(MemberServices::SECTIONS))],
            'layanan' => ['nullable', Rule::in(array_keys(MemberPanel::CATEGORIES))],
            'kategori' => ['nullable', Rule::in(array_keys(MemberPanel::CATEGORIES))],
            'sku' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'brand' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', Rule::in(array_keys(GameRegion::LABELS))],
            'favorit' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:64'],
            'type' => ['nullable', Rule::in(array_keys(BalanceMutation::LABELS))],
            'periode' => ['nullable', Rule::in(array_keys(MemberPanel::PERIODS))],
        ];
    }
}
