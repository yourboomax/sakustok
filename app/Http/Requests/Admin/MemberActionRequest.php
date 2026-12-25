<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MemberActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['freeze', 'unfreeze', 'adjust'])],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'amount' => ['required_if:action,adjust', 'nullable', 'integer', 'not_in:0', 'min:-1000000000', 'max:1000000000'],
            'request_id' => ['required_if:action,adjust', 'nullable', 'uuid'],
            'password' => ['required', 'current_password'],
            'otp' => ['required_if:action,adjust', 'nullable', 'string', 'max:10'],
        ];
    }
}
