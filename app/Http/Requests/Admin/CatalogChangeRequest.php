<?php

namespace App\Http\Requests\Admin;

use App\Services\CatalogConfirmation;
use Illuminate\Foundation\Http\FormRequest;

abstract class CatalogChangeRequest extends FormRequest
{
    protected function passwordRules(): array
    {
        if ($this->routeIs('admin.pricing.preview', 'admin.products.bulk.preview')) {
            return ['exclude'];
        }

        return ['bail', CatalogConfirmation::valid($this) ? 'sometimes' : 'required', 'string', 'current_password'];
    }

    protected function passedValidation(): void
    {
        // Hanya sandi yang benar-benar diperiksa boleh memulai jendela baru.
        if ($this->validated('password') !== null) {
            CatalogConfirmation::remember($this);
        }
    }
}
