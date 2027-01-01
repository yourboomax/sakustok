<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompanyRequest extends FormRequest
{
    public function rules(): array
    {
        $email = ['required', 'string', 'email:rfc', 'max:254'];

        return match ($this->route()->getName()) {
            'company.contact', 'member.contact' => ['name' => ['required', 'string', 'max:100'], 'email' => $email, 'message' => ['required', 'string', 'min:10', 'max:3000']],
            'company.subscribe' => ['newsletter_email' => $email],
            'company.testimonial' => ['display_name' => ['required', 'string', 'max:80'], 'quote' => ['required', 'string', 'min:10', 'max:500'], 'consent' => ['accepted']],
        };
    }

    public function messages(): array
    {
        return ['required' => 'Lengkapi kolom ini.', 'email' => 'Alamat email tidak valid.', 'min' => 'Isi setidaknya :min karakter.', 'max' => 'Maksimal :max karakter.', 'accepted' => 'Persetujuan publikasi diperlukan.'];
    }
}
