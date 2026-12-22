<?php

namespace App\Http\Requests;

use App\Services\AdminOperations;
use App\Services\Deposits\DepositMethods;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DepositRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'method' => ['required', 'string', Rule::in(array_keys(DepositMethods::active()))],
            'amount' => ['required', 'integer', 'min:'.max(1, app(AdminOperations::class)->settings()['min_deposit']), 'max:10000000'],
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
