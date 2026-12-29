<?php

namespace App\Http\Requests\Admin;

class RestoreSellerRequest extends CatalogChangeRequest
{
    public function rules(): array
    {
        return ['log' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:200'], 'password' => $this->passwordRules(), 'request_id' => ['required', 'uuid']];
    }
}
