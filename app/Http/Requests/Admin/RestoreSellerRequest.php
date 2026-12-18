<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class RestoreSellerRequest extends FormRequest
{
    public function rules(): array
    {
        return ['log' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:200'], 'password' => ['required', 'current_password'], 'request_id' => ['required', 'uuid']];
    }
}
