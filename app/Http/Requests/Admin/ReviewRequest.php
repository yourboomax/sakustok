<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewRequest extends FormRequest
{
    public function rules(): array
    {
        $transaction = $this->routeIs('admin.transactions.update');

        // Refund manual tidak lagi di sini: hanya lewat persetujuan dua admin.
        return [
            'action' => ['required', Rule::in($transaction ? ['flag', 'resolve', 'check'] : ['flag', 'resolve'])],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'request_id' => ['required', 'uuid'],
            'password' => [$transaction ? 'required_if:action,resolve' : 'required', 'nullable', 'current_password'],
            // Penutupan tinjauan deposit diajukan ke persetujuan dua admin.
            'otp' => [$transaction ? 'nullable' : 'required_if:action,resolve', 'nullable', 'string', 'max:10'],
        ];
    }
}
