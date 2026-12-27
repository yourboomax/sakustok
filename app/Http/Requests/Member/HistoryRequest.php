<?php

namespace App\Http\Requests\Member;

use App\Actions\MemberPanel;
use App\Services\MemberInsights;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HistoryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'grup' => ['nullable', Rule::in(array_keys(MemberInsights::GROUPS))],
            'status' => ['nullable', Rule::in(array_keys(MemberPanel::STATUSES))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('from'), 'after_or_equal:from')],
            'q' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function attributes(): array
    {
        return ['from' => 'tanggal mulai', 'until' => 'tanggal akhir', 'q' => 'pencarian'];
    }
}
