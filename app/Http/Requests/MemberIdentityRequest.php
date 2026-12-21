<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\NotDisposableEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class MemberIdentityRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $phone = preg_replace('/[\s().-]/', '', $this->textInput('whatsapp'));
        if (str_starts_with($phone, '+62')) {
            $phone = substr($phone, 1);
        } elseif (str_starts_with($phone, '08')) {
            $phone = '62'.substr($phone, 1);
        }
        $this->merge([
            'name' => trim(preg_replace('/\s+/', ' ', $this->textInput('name'))),
            'email' => strtolower(trim($this->textInput('email'))),
            'whatsapp' => $phone,
        ]);
    }

    private function textInput(string $key): string
    {
        $value = $this->input($key);

        return is_string($value) ? $value : '';
    }

    protected function identityRules(?User $member = null): array
    {
        $phone = Rule::unique(User::class, 'whatsapp');
        if ($member) {
            $phone->ignore($member);
        }

        return [
            'name' => ['required', 'string', 'min:3', 'max:100', "regex:/^[\pL\pM .'-]+$/u"],
            'email' => $member ? ['prohibited'] : [
                'bail', 'required', 'string', 'max:255', app()->isProduction() ? 'email:rfc,dns' : 'email:rfc',
                Rule::unique(User::class, 'email'), new NotDisposableEmail,
            ],
            'whatsapp' => ['required', 'regex:/^628[0-9]{7,12}$/', $phone],
        ];
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'Nama hanya boleh berisi huruf, spasi, titik, apostrof, atau tanda hubung.',
            'whatsapp.regex' => 'Masukkan nomor WhatsApp Indonesia yang valid, contoh 081234567890.',
            'whatsapp.unique' => 'Nomor WhatsApp ini sudah terdaftar.',
            'email.unique' => 'Email ini sudah terdaftar.',
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nama', 'whatsapp' => 'nomor WhatsApp', 'password' => 'kata sandi'];
    }
}
