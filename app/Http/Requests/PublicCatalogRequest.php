<?php

namespace App\Http\Requests;

use App\Support\GameRegion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublicCatalogRequest extends FormRequest
{
    public function rules(): array
    {
        return ['region' => ['nullable', 'string', Rule::in(array_keys(GameRegion::LABELS))]];
    }

    /** Tautan publik yang salah ketik tetap membuka wilayah pertama, bukan ditolak lalu kembali ke halaman sebelumnya. */
    protected function prepareForValidation(): void
    {
        $region = $this->query('region');
        $this->replace(['region' => is_string($region) && isset(GameRegion::LABELS[$region]) ? $region : null]);
    }
}
