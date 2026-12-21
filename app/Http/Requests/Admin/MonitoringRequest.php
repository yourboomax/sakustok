<?php

namespace App\Http\Requests\Admin;

use App\Actions\OperationsMonitor;
use App\Services\FraudMonitor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MonitoringRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'source' => ['nullable', 'string', Rule::in(array_keys(OperationsMonitor::SOURCES))],
            'recent' => ['nullable', 'boolean'], 'errors' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('from'), 'after_or_equal:from')],
            'user_id' => ['nullable', 'integer', 'min:1'], 'id' => ['nullable', 'integer', 'min:1'],
            'ip' => ['nullable', 'ip'], 'http' => ['nullable', 'integer', 'between:100,599'],
            'case' => ['nullable', 'integer', 'min:1'], 'level' => ['nullable', 'in:warning,critical'],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'state' => ['nullable', 'string', Rule::in(array_keys(OperationsMonitor::STATES))],
            'rule' => ['nullable', 'string', Rule::in(array_keys(FraudMonitor::RULES))],
        ];
    }
}
