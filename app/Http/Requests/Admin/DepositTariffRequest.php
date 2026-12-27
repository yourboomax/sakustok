<?php

namespace App\Http\Requests\Admin;

use App\Services\Deposits\DepositTariff;
use Illuminate\Foundation\Http\FormRequest;

final class DepositTariffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'unique_enabled' => ['sometimes', 'boolean'],
            'admin_fee' => ['required', 'integer', 'min:0', 'max:'.DepositTariff::MAX_ADMIN],
            'deduction_percent' => ['required', 'string', 'max:6'],
            'reason' => ['required', 'string', 'min:5', 'max:250'],
            'password' => ['required', 'string', 'current_password'],
        ];
    }

    public function messages(): array
    {
        return [
            'admin_fee.*' => 'Isi biaya admin dalam rupiah, dari 0 sampai 10.000.',
            'deduction_percent.*' => 'Isi persentase potongan dari 0 sampai 10.',
            'reason.*' => 'Tulis alasan perubahan tarif dalam 5–250 karakter.',
        ];
    }
}
