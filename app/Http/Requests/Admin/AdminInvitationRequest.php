<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

final class AdminInvitationRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = ['current_password' => ['required', 'string', 'max:255']];
        if ($this->routeIs('admin.team.store')) {
            $rules['name'] = ['required', 'string', 'min:2', 'max:100', 'not_regex:/[\pC<>]/u'];
            $rules['email'] = ['required', 'string', 'max:254', 'email:filter'];
        }
        if ($this->routeIs('admin.team.approve', 'admin.team.revoke')) {
            $rules['otp'] = ['required', 'string', 'regex:/^[0-9]{6}$/D'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.*' => 'Isi nama lengkap sepanjang 2 sampai 100 karakter.',
            'email.*' => 'Gunakan alamat email yang valid.',
            'current_password.*' => 'Masukkan kata sandi Anda.',
            'otp.*' => 'Masukkan enam angka dari autentikator Anda.',
        ];
    }
}
