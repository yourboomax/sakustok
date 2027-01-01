<?php

namespace App\Http\Requests\Admin;

use App\Services\CompanyService;
use Illuminate\Foundation\Http\FormRequest;

class CompanySettingsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $phone = $this->input('support_whatsapp');
        if (is_string($phone)) {
            $digits = preg_replace('/[ ().-]/', '', $phone);
            $this->merge(['support_whatsapp' => preg_replace('/\A(?:0|\+62)(?=8)/', '62', $digits)]);
        }
    }

    public function rules(): array
    {
        $rules = array_map(fn ($rules) => ['present', 'nullable', ...$rules], CompanyService::CONTACT_RULES);
        $rules['support_whatsapp'][0] = 'sometimes';

        return $rules;
    }

    public function messages(): array
    {
        return [
            'hotline.regex' => 'Masukkan nomor telepon dengan 6 hingga 15 digit atau kosongkan kolom ini.',
            'support_whatsapp.regex' => 'Masukkan nomor WhatsApp Indonesia yang diawali 08 atau +628.',
        ];
    }
}
