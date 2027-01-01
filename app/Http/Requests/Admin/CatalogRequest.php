<?php

namespace App\Http\Requests\Admin;

use App\Support\ProductInputProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CatalogRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->routeIs('admin.categories.*')) {
            return [
                'name' => ['required', 'string', 'max:80'],
                'slug' => ['required', 'alpha_dash:ascii', 'max:80', Rule::unique('categories')->ignore($this->route('category'))],
                'type' => ['required', 'in:game,pulsa,data,voucher,ppob,streaming,social,digital'],
            ];
        }

        return [
            'sku' => [$this->route('product') ? 'prohibited' : 'required', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/', 'unique:products,sku'],
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->whereNot('type', 'sandbox')],
            'brand' => ['required', 'string', 'max:100'], 'name' => ['required', 'string', $this->route('product')?->perThousand() ? 'max:190' : 'max:120'],
            'status' => ['required', 'in:active,inactive,disturbed'], 'locked' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000', 'not_regex:/<[!\/?a-z]/i'],
            'process_estimate' => ['nullable', 'integer', 'between:1,65535'],
            'notes' => ['nullable', 'string', 'max:500', 'not_regex:/<[!\/?a-z]/i'],
            'needs_zone' => ['required', 'boolean'],
            'input_profile' => ['nullable', Rule::in(array_keys(ProductInputProfile::DESTINATION_PROFILES))],
            'zone_profile' => ['nullable', Rule::in(array_keys(ProductInputProfile::ZONE_PROFILES))],
            'zone_label' => ['nullable', 'string', 'max:40'],
            'price' => ['required', 'integer', 'between:1,10000000000'],
            'min_margin' => ['sometimes', 'required', 'integer', 'between:0,1000000000', 'lt:price'],
        ];
    }
}
