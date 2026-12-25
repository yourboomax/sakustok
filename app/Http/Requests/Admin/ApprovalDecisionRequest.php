<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApprovalDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'actual_cost' => ['prohibited'],
            'payload' => ['prohibited'],
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'decision_request_id' => ['required', 'uuid'],
            'password' => ['required', 'current_password'],
            'otp' => ['required', 'string', 'max:10'],
            // Hasil pemeriksaan mandiri untuk bukti alternatif, diketik ulang dari sumber resmi.
            'check' => ['nullable', 'array:method,reference,ref_id,customer_no,status'],
            'check.*' => ['nullable', 'string', 'max:100'],
        ];
    }
}
