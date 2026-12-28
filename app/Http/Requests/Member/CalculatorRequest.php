<?php

namespace App\Http\Requests\Member;

use App\Support\SocialInput;
use Illuminate\Foundation\Http\FormRequest;

final class CalculatorRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:64'], 'sku' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            'channel' => ['nullable', 'in:api,panel'], 'markup' => ['nullable', 'string', 'max:6'],
            'fee' => ['nullable', 'integer', 'between:0,1000000000'], 'quantity' => ['nullable', 'integer', 'between:1,10000'],
            'units' => ['nullable', 'integer', 'between:1,'.SocialInput::MAX_QUANTITY],
            'round' => ['nullable', 'in:1,100,500,1000'],
        ];
    }

    public function messages(): array
    {
        return ['fee.*' => 'Periksa biaya per pesanan.', 'quantity.*' => 'Isi jumlah pesanan antara 1 dan 10.000.',
            'units.*' => 'Periksa jumlah unit per pesanan.'];
    }
}
