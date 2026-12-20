<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RevokeCredentialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->hasVerifiedEmail();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'mode' => $this->route('mode'),
        ]);
    }

    public function rules(): array
    {
        return [
            'mode' => ['required', Rule::in(['production', 'sandbox'])],
            'password' => ['required', 'current_password'],
            'reason' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'mode.*' => 'Mode API tidak valid.',
            'password.*' => 'Konfirmasi kata sandi akun Anda.',
            'reason.string' => 'Alasan pencabutan harus berupa teks.',
            'reason.max' => 'Alasan pencabutan maksimal 200 karakter.',
        ];
    }

    public function resolvedErrorBag(): string
    {
        return $this->route('mode') === 'production' ? 'revokeProduction' : 'revokeSandbox';
    }

    protected function failedValidation(Validator $validator): void
    {
        throw (new ValidationException($validator))
            ->errorBag($this->resolvedErrorBag())
            ->redirectTo($this->getRedirectUrl());
    }
}
