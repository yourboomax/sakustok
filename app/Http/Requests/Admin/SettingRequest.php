<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class SettingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'min_deposit' => ['required', 'integer', 'between:10000,10000000'],
            'default_margin' => ['required', 'integer', 'between:0,10000000'],
            'password' => ['required', 'current_password'],
        ];
    }
}
