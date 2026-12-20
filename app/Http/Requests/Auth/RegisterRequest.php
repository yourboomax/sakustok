<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Rules\NotDisposableEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $phone = preg_replace('/[\s().-]/', '', (string) $this->input('whatsapp'));
        if (str_starts_with($phone, '+62')) {
            $phone = substr($phone, 1);
        } elseif (str_starts_with($phone, '08')) {
            $phone = '62'.substr($phone, 1);
        }
        $this->merge([
            'name' => trim(preg_replace('/\s+/', ' ', (string) $this->input('name'))),
            'email' => strtolower(trim((string) $this->input('email'))),
            'whatsapp' => $phone,
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:100', "regex:/^[\pL\pM .'-]+$/u"],
            'email' => ['required', 'string', 'max:255', app()->isProduction() ? 'email:rfc,dns' : 'email:rfc',
                Rule::unique(User::class, 'email'), new NotDisposableEmail],
            'whatsapp' => ['required', 'regex:/^628[0-9]{7,12}$/', Rule::unique(User::class, 'whatsapp')],
            'password' => ['required', 'confirmed', Password::defaults()],
            'terms' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.regex' => 'Nama hanya boleh berisi huruf, spasi, titik, apostrof, atau tanda hubung.',
            'whatsapp.regex' => 'Masukkan nomor WhatsApp Indonesia yang valid, contoh 081234567890.',
            'whatsapp.unique' => 'Nomor WhatsApp ini sudah terdaftar.',
            'email.unique' => 'Email ini sudah terdaftar. Silakan masuk atau atur ulang kata sandi.',
            'terms.accepted' => 'Anda harus menyetujui Ketentuan Layanan dan Kebijakan Privasi.',
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nama', 'whatsapp' => 'nomor WhatsApp', 'password' => 'kata sandi'];
    }
}
