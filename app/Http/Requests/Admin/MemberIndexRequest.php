<?php

namespace App\Http\Requests\Admin;

use App\Support\AuditLabel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MemberIndexRequest extends FormRequest
{
    public function rules(): array
    {
        $statuses = match ($this->route()->getName()) {
            'admin.members.index' => ['active', 'frozen'],
            'admin.transactions.index', 'admin.transactions.export' => ['pending', 'success', 'failed'],
            'admin.deposits.index', 'admin.deposits.export' => ['unpaid', 'paid', 'expired', 'failed'],
            'admin.products.bulk', 'admin.products.sellers' => ['active', 'inactive', 'disturbed'],
            'admin.products.index' => ['active', 'inactive', 'disturbed', 'archived'],
            default => [],
        };

        return [
            'q' => ['nullable', 'string', 'max:100'],
            'deposit_id' => ['nullable', 'integer', 'min:1'],
            'breakdown' => ['nullable', 'boolean'],
            'premium' => ['nullable', 'boolean'],
            'status' => ['nullable', 'string', Rule::in($statuses)],
            'mode' => ['nullable', 'in:sandbox,production'],
            'today' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'review' => ['nullable', 'boolean'], 'stale' => ['nullable', 'boolean'],
            'category' => ['nullable', 'integer', 'min:1'],
            'brand' => ['nullable', 'string', 'max:100'],
            'product' => ['nullable', 'integer', 'min:1'],
            'batch' => ['nullable', 'integer', 'between:1,10000'],
            'group' => ['nullable', 'string', Rule::in(array_keys(AuditLabel::GROUPS))],
        ];
    }
}
