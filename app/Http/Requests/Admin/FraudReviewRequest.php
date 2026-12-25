<?php

namespace App\Http\Requests\Admin;

use App\Actions\OperationsMonitor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FraudReviewRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'state' => ['required', 'string', Rule::in(array_keys(OperationsMonitor::STATES))],
            'note' => ['required', 'string', 'min:5', 'max:200'],
            'version' => ['required', 'string', 'size:64'],
            // Wajib untuk penutupan alert finansial yang diajukan ke persetujuan dua admin.
            'password' => ['nullable', 'string'],
            'request_id' => ['nullable', 'uuid'],
            'otp' => ['nullable', 'string', 'max:10'],
        ];
    }

    public function messages(): array
    {
        return ['note.*' => 'Masukkan catatan pemeriksaan sepanjang 5 sampai 200 karakter.', 'version.*' => 'Muat ulang bukti dan coba lagi.'];
    }
}
