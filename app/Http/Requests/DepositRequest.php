<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DepositRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'method' => ['required', 'string', Rule::in(array_keys(config('h2h.tripay.methods')))],
            'amount' => ['required', 'integer', 'min:'.max(1, config('h2h.tripay.minimum')), 'max:10000000'],
        ];
    }

    public function messages(): array
    {
        return [
            'method.*' => 'Pilih metode pembayaran yang tersedia.',
            'amount.*' => 'Periksa nominal deposit dan batas pembayaran.',
        ];
    }
}
