<?php

namespace App\Http\Requests\Member;

use Illuminate\Foundation\Http\FormRequest;

class FavoriteRequest extends FormRequest
{
    public function rules(): array
    {
        // Parameter lain diabaikan; kepemilikan selalu diambil dari sesi, bukan dari input.
        return [
            'sku' => ['required', 'string', 'max:64'],
            'save' => ['required', 'boolean'],
        ];
    }
}
