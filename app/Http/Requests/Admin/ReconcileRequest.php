<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ReconcileRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'day' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'reported' => ['required', 'integer', 'between:0,999999999999999'],
        ];
    }
}
