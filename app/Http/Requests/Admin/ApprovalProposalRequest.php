<?php

namespace App\Http\Requests\Admin;

use App\Services\ApprovalService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApprovalProposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in([ApprovalService::EXCESS, 'transaction.evidence', 'transaction.release_sn', 'transaction.refund', 'transaction.resolve'])],
            'note' => ['required_if:type,'.ApprovalService::EXCESS, 'nullable', 'string', 'min:5', 'max:200'],
            'actual_cost' => ['prohibited'],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
            'request_id' => ['required', 'uuid'],
            'password' => ['required', 'current_password'],
            'otp' => ['required', 'string', 'max:10'],
            // Bukti alternatif: artefak asli, referensi yang dapat diperiksa ulang, dan pernyataan admin.
            'artifact' => ['required_if:type,transaction.evidence', 'nullable', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:2048'],
            'source' => ['required_if:type,transaction.evidence', 'nullable', Rule::in(array_keys(ApprovalService::EVIDENCE_SOURCES))],
            'reference' => ['required_if:type,transaction.evidence', 'nullable', 'string', 'min:3', 'max:100'],
            'observed_at' => ['required_if:type,transaction.evidence', 'nullable', 'date', 'before_or_equal:tomorrow'],
            // SN sengaja tidak diterima: SN hanya boleh berasal dari bukti pemasok.
            'statement' => ['required_if:type,transaction.evidence', 'nullable', 'array:ref_id,customer_no,buyer_sku_code,status,rc'],
            'statement.*' => ['nullable', 'string', 'max:100'],
        ];
    }
}
