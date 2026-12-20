<?php

namespace App\Http\Requests\Admin;

use App\Models\Announcement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AnnouncementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
            'level' => ['required', Rule::in(array_keys(Announcement::LEVELS))],
            'is_published' => ['nullable', 'boolean'],
            'active_until' => ['nullable', 'date'],
        ];
    }
}
