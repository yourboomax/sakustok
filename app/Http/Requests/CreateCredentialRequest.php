<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateCredentialRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('ip_whitelist'))) {
            $this->merge(['ip_whitelist' => preg_split('/[\s,]+/', $this->input('ip_whitelist'), -1, PREG_SPLIT_NO_EMPTY)]);
        }
    }

    public function rules(): array
    {
        return [
            'version' => ['sometimes', 'string', 'max:64'],
            'password' => ['required', 'current_password'], 'mode' => ['required', 'in:production,sandbox'],
            'ip_whitelist' => ['required_if:mode,production', 'nullable', 'array', 'max:20'],
            'ip_whitelist.*' => ['required', 'ip'],
            'webhook_url' => ['nullable', 'string', 'url:https', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'version.*' => 'Muat ulang pengaturan API sebelum menyimpan.', 'password.*' => 'Konfirmasi kata sandi akun Anda.', 'ip_whitelist.*' => 'Masukkan IP server produksi yang valid.',
            'ip_whitelist.*.ip' => 'Alamat IP tidak valid.', 'webhook_url.*' => 'Masukkan URL webhook HTTPS yang valid.',
        ];
    }
}
