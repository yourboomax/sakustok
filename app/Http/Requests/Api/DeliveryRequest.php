<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Referensi ada di body supaya ikut ditandatangani. Tanda tangan GET tidak mengikat isi URL. */
class DeliveryRequest extends FormRequest
{
    public function rules(): array
    {
        return ['ref_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,100}\z/']];
    }

    /**
     * Tanda tangan tidak memuat nama endpoint. Tanpa batas ini, badan pesanan yang sudah ditandatangani
     * dapat dikirim ulang ke sini untuk membaca data akun pesanan tersebut.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if (array_diff(array_keys($this->all()), ['ref_id']) !== []) {
                $validator->errors()->add('ref_id', 'Kirim hanya ref_id.');
            }
        }];
    }
}
