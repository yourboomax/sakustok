<?php

namespace App\Http\Requests;

use App\Services\MemberServices;
use App\Services\VariantFilter;
use App\Support\CategoryLabel;
use App\Support\GameRegion;
use App\Support\SocialService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublicCatalogRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'region' => ['nullable', 'string', Rule::in(array_keys(GameRegion::LABELS))],
            'kategori' => ['nullable', 'string', Rule::in([...array_keys(CategoryLabel::TYPES), ...MemberServices::filters()])],
            'jenis_paket' => ['nullable', 'string', Rule::in(array_keys(VariantFilter::KINDS))],
            'tipe' => ['nullable', 'string', Rule::in(array_keys(SocialService::TYPES))],
            'brand' => ['nullable', 'string', 'max:100'], 'q' => ['nullable', 'string', 'max:64'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /** Tautan publik yang salah ketik tetap membuka wilayah pertama, bukan ditolak lalu kembali ke halaman sebelumnya. */
    protected function prepareForValidation(): void
    {
        $region = $this->query('region');
        $category = $this->query('kategori');
        $kind = $this->query('jenis_paket');
        $service = $this->query('tipe');
        $page = filter_var($this->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $limit = fn (string $key, int $length) => is_string($this->query($key)) ? mb_substr(trim($this->query($key)), 0, $length) : null;
        $this->replace(array_filter([
            'region' => is_string($region) && isset(GameRegion::LABELS[$region]) ? $region : null,
            'kategori' => is_string($category) && (isset(CategoryLabel::TYPES[$category]) || in_array($category, MemberServices::filters(), true)) ? $category : null,
            'jenis_paket' => is_string($kind) && isset(VariantFilter::KINDS[$kind]) ? $kind : null,
            'tipe' => is_string($service) && isset(SocialService::TYPES[$service]) ? $service : null,
            'brand' => $limit('brand', 100), 'q' => $limit('q', 64), 'page' => $page ?: null,
        ], fn ($value) => filled($value)));
    }
}
