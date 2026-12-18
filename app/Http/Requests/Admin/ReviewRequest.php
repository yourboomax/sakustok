<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in($this->routeIs('admin.transactions.update') ? ['flag', 'resolve', 'check', 'refund'] : ['flag', 'resolve'])],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'password' => ['required_if:action,refund', 'nullable', 'current_password'],
        ];
    }
}
