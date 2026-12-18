<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TripayCallbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        $secret = config('h2h.tripay.private_key');

        return filled($secret) && $this->isJson() && ! $this->query->count()
            && $this->header('X-Callback-Event') === 'payment_status'
            && hash_equals(hash_hmac('sha256', $this->getContent(), $secret), (string) $this->header('X-Callback-Signature'));
    }

    public function rules(): array
    {
        return [
            'merchant_ref' => ['required', 'string', 'max:100'], 'reference' => ['required', 'string', 'max:100'],
            'payment_method_code' => ['required', 'string'], 'is_closed_payment' => ['required', 'integer', 'in:1'],
            'total_amount' => ['required', 'integer', 'min:1'], 'fee_customer' => ['required', 'integer', 'min:0'],
            'amount_received' => ['required', 'integer', 'min:0'], 'status' => ['required', 'in:PAID,EXPIRED,FAILED,REFUND'],
            'paid_at' => ['nullable', 'required_if:status,PAID', 'integer', 'min:1', 'max:4102444800'],
        ];
    }
}
