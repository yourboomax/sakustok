<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TripayCallbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        $secret = config('h2h.tripay.private_key');

        return $secret !== config('h2h.tripay_sandbox.private_key')
            && ! str_starts_with(strtoupper((string) config('h2h.tripay.key')), 'DEV-')
            && $this->validSignature($secret);
    }

    protected function validSignature(mixed $secret): bool
    {
        return is_string($secret) && filled($secret) && $this->isJson() && ! $this->query->count()
            && $this->header('X-Callback-Event') === 'payment_status'
            && hash_equals(hash_hmac('sha256', $this->getContent(), $secret), (string) $this->header('X-Callback-Signature'));
    }

    public function validationData(): array
    {
        // Validate the exact signed values, before TrimStrings or other input normalization.
        $data = json_decode($this->getContent(), true);

        return is_array($data) ? $data : [];
    }

    public function rules(): array
    {
        return [
            'merchant_ref' => ['required', 'string', 'max:100'], 'reference' => ['required', 'string', 'max:100'],
            'payment_method_code' => ['required', 'string'], 'is_closed_payment' => ['required', 'integer', 'in:1'],
            'total_amount' => ['required', 'integer', 'min:1'], 'fee_customer' => ['required', 'integer', 'min:0'],
            'fee_merchant' => ['required', 'integer', 'min:0'], 'total_fee' => ['required', 'integer', 'min:0'],
            'amount_received' => ['required', 'integer', 'min:0'], 'status' => ['required', 'in:PAID,EXPIRED,FAILED,REFUND'],
            'paid_at' => ['nullable', 'required_if:status,PAID', 'integer', 'min:1', 'max:4102444800'],
        ];
    }
}
