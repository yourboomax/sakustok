<?php

namespace App\Http\Requests;

class UpdateCredentialRequest extends CreateCredentialRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['mode' => $this->route('mode')]);
        parent::prepareForValidation();
    }

    public function rules(): array
    {
        return [...parent::rules(), 'version' => ['required', 'string', 'size:64']];
    }
}
