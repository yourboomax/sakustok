<?php

namespace App\Http\Requests\Member;

use App\Actions\MemberPanel;
use App\Models\BalanceMutation;
use App\Services\MemberInsights;
use App\Services\MemberServices;
use App\Services\VariantFilter;
use App\Support\GameRegion;
use App\Support\SocialService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CatalogFilterRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'grup' => ['nullable', Rule::in(array_keys(MemberInsights::GROUPS))],
            'jenis' => ['nullable', Rule::in(MemberServices::keys())],
            'layanan' => ['nullable', Rule::in(array_keys(MemberPanel::CATEGORIES))],
            'kategori' => ['nullable', Rule::in([...array_keys(MemberPanel::CATEGORIES), ...MemberServices::filters()])],
            'sku' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'brand' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', Rule::in(array_keys(GameRegion::LABELS))],
            'jenis_paket' => ['nullable', 'string', Rule::in(array_keys(VariantFilter::KINDS))],
            'tipe' => ['nullable', 'string', Rule::in(array_keys(SocialService::TYPES))],
            'urut' => ['nullable', 'string', Rule::in(['termurah', 'termahal', 'nama'])],
            'tersedia' => ['sometimes', 'boolean'],
            'favorit' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:64'],
            'type' => ['nullable', Rule::in(array_keys(BalanceMutation::LABELS))],
            'periode' => ['nullable', Rule::in(array_keys(MemberPanel::PERIODS))],
        ];
    }
}
