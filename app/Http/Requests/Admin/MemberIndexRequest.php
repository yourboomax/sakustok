<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MemberIndexRequest extends FormRequest
{
    public function rules(): array
    {
        $statuses = match ($this->route()->getName()) {
            'admin.members.index' => ['active', 'frozen'],
            'admin.transactions.index' => ['pending', 'success', 'failed'],
            'admin.deposits.index' => ['unpaid', 'paid', 'expired', 'failed'],
            'admin.products.index' => ['active', 'inactive', 'disturbed'],
            default => [],
        };

        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in($statuses)],
            'mode' => ['nullable', 'in:sandbox,production'],
            'today' => ['nullable', 'boolean'],
            'review' => ['nullable', 'boolean'], 'stale' => ['nullable', 'boolean'],
        ];
    }
}
