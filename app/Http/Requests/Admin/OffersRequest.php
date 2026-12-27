<?php

namespace App\Http\Requests\Admin;

use App\Services\CatalogSyncService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OffersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:new,mapped,unavailable'],
            'category' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', Rule::in(CatalogSyncService::sources())],
        ];
    }
}
