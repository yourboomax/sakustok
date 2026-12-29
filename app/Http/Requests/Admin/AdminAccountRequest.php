<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class AdminAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->routeIs('admin-password.store')
            || ($this->routeIs('admin.team.store') && $this->user()?->isAdmin() && $this->user()->hasTwoFactor());
    }

    public function rules(): array
    {
        $rules = [
            'email' => ['required', 'string', 'max:254', 'email:filter'],
            'password' => ['bail', 'required', 'string', 'confirmed', 'min:14', 'max:72',
                function ($attribute, $value, $fail) {
                    if (strlen($value) > 72 || str_contains($value, "\0")) {
                        $fail('Gunakan kata sandi maksimal 72 byte tanpa karakter kontrol.');
                    }
                }, Password::defaults()->letters()->numbers()],
        ];

        if ($this->routeIs('admin.team.store')) {
            $rules['name'] = ['required', 'string', 'min:2', 'max:100', 'not_regex:/[\pC<>]/u'];
            $rules['current_password'] = ['required', 'string', 'max:255'];
            $rules['password'][] = 'different:current_password';
        } else {
            $rules['code'] = ['required', 'string', 'regex:/^[A-Za-z0-9]{40}$/D'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.*' => 'Isi nama lengkap sepanjang 2 sampai 100 karakter.',
            'email.*' => 'Gunakan alamat email yang valid.',
            'current_password.*' => 'Masukkan kata sandi Anda.',
            'code.*' => 'Salin kode lengkap dari email.',
            'password.confirmed' => 'Kedua kata sandi baru harus sama.',
            'password.different' => 'Gunakan kata sandi yang berbeda dari sandi Anda.',
            'password.*' => 'Gunakan minimal 14 karakter dengan huruf dan angka, maksimal 72 byte.',
        ];
    }
}
