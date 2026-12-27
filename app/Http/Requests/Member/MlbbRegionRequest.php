<?php

namespace App\Http\Requests\Member;

use Illuminate\Foundation\Http\FormRequest;

final class MlbbRegionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->session()->forget('mlbb.result');
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'in:sample,check'],
            'player' => ['exclude_unless:action,check', 'required', 'string', 'regex:/\A[0-9]{5,12}\z/'],
            'zone' => ['exclude_unless:action,check', 'required', 'string', 'regex:/\A[0-9]{3,5}\z/'],
        ];
    }

    public function messages(): array
    {
        return ['player.*' => 'User ID harus berisi 5 sampai 12 angka.', 'zone.*' => 'Zone ID harus berisi 3 sampai 5 angka.'];
    }
}
