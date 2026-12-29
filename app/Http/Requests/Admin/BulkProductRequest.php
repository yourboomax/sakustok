<?php

namespace App\Http\Requests\Admin;

use App\Services\AdminBulkCatalog;
use Illuminate\Validation\Rule;

class BulkProductRequest extends CatalogChangeRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'category' => ['nullable', 'integer', 'min:1'],
            'brand' => ['nullable', 'string', 'max:100'],
            'product' => ['nullable', 'integer', 'min:1'],
            'batch' => ['nullable', 'integer', 'between:1,10000'],
            'q' => ['nullable', 'string', 'max:100'],
            'filter_status' => ['nullable', 'in:active,inactive,disturbed'],
            // ID dikirim sebagai checkbox; batasi jumlahnya agar satu aksi tetap wajar.
            'product_ids' => ['required', 'array', 'min:1', 'max:'.AdminBulkCatalog::MAX_SELECTION],
            'product_ids.*' => ['integer', 'min:1', 'distinct'],
            'markup_type' => ['nullable', Rule::in(['nominal', 'percent'])],
            // Nilai markup boleh 0 atau negatif (turun harga), kecuali untuk persen yang dibatasi di withValidator.
            'markup_value' => ['nullable', 'integer', 'between:-1000000000,1000000000'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'disturbed'])],
            'password' => $this->passwordRules(),
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('markup_type') === null && $this->input('status') === null) {
                $validator->errors()->add('markup_type', 'Pilih markup harga atau status baru.');
            }
            if ($this->input('markup_type') !== null && $this->input('markup_value') === null) {
                $validator->errors()->add('markup_value', 'Isi nilai markup.');
            }
            if ($this->input('markup_type') === 'percent' && $this->input('markup_value') !== null
                && ((int) $this->input('markup_value') <= -100 || (int) $this->input('markup_value') > 1000)) {
                $validator->errors()->add('markup_value', 'Markup persen harus antara -99 dan 1000.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'password.current_password' => 'Konfirmasi kata sandi admin yang benar.',
            'product_ids.required' => 'Pilih minimal satu produk.',
            'product_ids.max' => 'Maksimal 500 produk per aksi.',
        ];
    }
}
