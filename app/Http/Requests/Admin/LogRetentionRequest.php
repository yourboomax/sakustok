<?php

namespace App\Http\Requests\Admin;

use App\Services\LogRetention;
use Illuminate\Foundation\Http\FormRequest;

class LogRetentionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            ...LogRetention::rules(),
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'password' => ['required', 'string', 'current_password'],
        ];
    }
}
