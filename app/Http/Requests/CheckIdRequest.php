<?php

namespace App\Http\Requests;

class CheckIdRequest extends OrderRequest
{
    public function rules(): array
    {
        return array_intersect_key(parent::rules(), array_flip(['sku', 'destination', 'zone']));
    }
}
