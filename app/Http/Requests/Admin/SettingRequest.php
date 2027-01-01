<?php

namespace App\Http\Requests\Admin;

use App\Services\ImportAllCatalogOffers;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class SettingRequest extends FormRequest
{
    public function rules(ImportAllCatalogOffers $importer): array
    {
        return [
            'min_deposit' => ['required', 'integer', 'between:10000,10000000'],
            'default_margin' => ['sometimes', 'required', function (string $attribute, mixed $value, Closure $fail) use ($importer) {
                if ($importer->parseDefaultMargin($value) === null) {
                    $fail('Margin awal harus berupa digit rupiah dari 0 sampai 10000000 tanpa pemisah.');
                }
            }],
            'password' => ['required', 'current_password'],
            'site_name' => ['nullable', 'string', 'max:60'],
            'maintenance_message' => ['nullable', 'string', 'max:300'],
        ];
    }
}
