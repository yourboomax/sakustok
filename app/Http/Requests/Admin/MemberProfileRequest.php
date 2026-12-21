<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\MemberIdentityRequest;
use Illuminate\Validation\Rule;

class MemberProfileRequest extends MemberIdentityRequest
{
    public function authorize(): bool
    {
        $member = $this->route('member');

        return $this->user()?->isAdmin() && ($member === null || $member->role === 'member');
    }

    public function rules(): array
    {
        $member = $this->route('member');

        return [
            ...$this->identityRules($member),
            'status' => ['required', 'string', Rule::in(['active', 'frozen'])],
            'password' => $member ? ['bail', 'required', 'string', 'current_password'] : ['prohibited'],
            'reason' => $member ? ['nullable', 'string', 'min:5', 'max:200'] : ['prohibited'],
            'role' => ['prohibited'],
            'email_verified_at' => ['prohibited'],
            'balance' => ['prohibited'],
            'amount' => ['prohibited'],
        ];
    }
}
