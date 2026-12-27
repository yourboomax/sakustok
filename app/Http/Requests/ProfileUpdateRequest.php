<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Rules\NotDisposableEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
        // Samakan normalisasi dengan pendaftaran: 0812... dan +62... disimpan sebagai 62812...
        $phone = preg_replace('/[\s().-]/', '', (string) $this->input('whatsapp'));
        if (str_starts_with($phone, '+62')) {
            $phone = substr($phone, 1);
        } elseif (str_starts_with($phone, '08')) {
            $phone = '62'.substr($phone, 1);
        }
        $this->merge(['whatsapp' => $phone]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'store_name' => ['sometimes', 'nullable', 'string', 'max:60', 'not_regex:/[<>\p{Cc}\p{Cf}]/u'],
            'whatsapp' => ['required', 'regex:/^628[0-9]{7,12}$/', Rule::unique(User::class, 'whatsapp')->ignore($this->user()->id)],
            'email' => [
                'required',
                'string',
                'lowercase',
                app()->isProduction() ? 'email:rfc,dns' : 'email:rfc',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
                new NotDisposableEmail,
            ],
        ];
    }

    public function messages(): array
    {
        return ['store_name.*' => 'Gunakan nama toko hingga 60 karakter tanpa tanda kurung sudut atau karakter kontrol.'];
    }
}
