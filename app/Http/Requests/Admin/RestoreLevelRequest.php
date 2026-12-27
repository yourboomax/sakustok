<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class RestoreLevelRequest extends FormRequest
{
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:5', 'max:200'], 'password' => ['required', 'current_password']];
    }

    public function messages(): array
    {
        return ['reason.*' => 'Tulis alasan pemulihan dalam 5 sampai 200 karakter.', 'password.*' => 'Konfirmasi kata sandi admin.'];
    }
}
