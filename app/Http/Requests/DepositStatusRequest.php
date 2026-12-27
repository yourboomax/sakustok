<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class DepositStatusRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }
}
