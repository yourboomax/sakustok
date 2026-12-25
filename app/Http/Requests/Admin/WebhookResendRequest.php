<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class WebhookResendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'event_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'request_id' => ['required', 'uuid'],
            'password' => ['required', 'current_password'],
        ];
    }
}
