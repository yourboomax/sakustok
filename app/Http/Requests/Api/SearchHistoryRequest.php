<?php

namespace App\Http\Requests\Api;

use App\Models\BalanceMutation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filter dikirim sebagai JSON karena parameter URL tidak tercakup tanda tangan. */
class SearchHistoryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'until' => ['sometimes', 'date_format:Y-m-d', Rule::when($this->filled('from'), 'after_or_equal:from')],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string', 'max:1000'],
            ...($this->is('api/v1/mutations/*') ? [
                'type' => ['sometimes', 'string', Rule::in(array_keys(BalanceMutation::LABELS))],
            ] : [
                'status' => ['sometimes', 'string', 'in:pending,success,failed'],
                'sku' => ['sometimes', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'],
            ]),
        ];
    }
}
