<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CompanySettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'address' => ['present', 'nullable', 'string', 'max:250'],
            'hotline' => ['present', 'nullable', 'string', 'regex:/\A[+0-9() .-]{6,30}\z/'],
            'support_email' => ['present', 'nullable', 'email', 'max:254'],
        ];
    }
}
