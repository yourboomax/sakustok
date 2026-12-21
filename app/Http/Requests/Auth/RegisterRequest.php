<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\MemberIdentityRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends MemberIdentityRequest
{
    public function rules(): array
    {
        return [
            ...$this->identityRules(),
            'password' => ['required', 'confirmed', Password::defaults()],
            'terms' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'email.unique' => 'Email ini sudah terdaftar. Silakan masuk atau atur ulang kata sandi.',
            'terms.accepted' => 'Anda harus menyetujui Ketentuan Layanan dan Kebijakan Privasi.',
        ];
    }
}
