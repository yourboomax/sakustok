<?php

namespace App\Http\Requests\Admin;

use App\Services\CompanyService;
use Illuminate\Foundation\Http\FormRequest;

class CompanySettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return array_map(fn ($rules) => ['present', 'nullable', ...$rules], CompanyService::CONTACT_RULES);
    }

    public function messages(): array
    {
        return ['hotline.regex' => 'Masukkan nomor telepon dengan 6 hingga 15 digit atau kosongkan kolom ini.'];
    }
}
