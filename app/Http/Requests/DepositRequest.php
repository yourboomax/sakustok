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
            'quote' => [Rule::requiredIf($this->routeIs('deposits.store') && $this->expectsJson()), 'nullable', 'string', 'max:4096'],
            'terms' => [Rule::when($this->filled('quote'), ['required', 'accepted'])],
            'method' => ['required', 'string', Rule::in(array_keys(DepositMethods::forMember($this->user())))],
            'amount' => ['required', 'integer', 'min:'.max(1, app(AdminOperations::class)->settings()['min_deposit']), 'max:10000000'],
        ];
    }

    public function messages(): array
    {
        return [
            'quote.*' => 'Periksa kembali rincian deposit.',
            'terms.*' => 'Setujui rincian dan ketentuan deposit sebelum membuat tagihan.',
            'method.*' => 'Pilih metode pembayaran yang tersedia.',
            'amount.*' => 'Periksa nominal deposit dan batas pembayaran.',
        ];
    }
}
