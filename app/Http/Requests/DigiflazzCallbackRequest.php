<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DigiflazzCallbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        $secret = config('h2h.callback_secret');

        return filled($secret) && $this->isJson() && ! $this->query->count()
            && hash_equals('sha1='.hash_hmac('sha1', $this->getContent(), $secret), (string) $this->header('X-Hub-Signature'));
    }

    /**
     * Validasi nilai persis yang ditandatangani, sebelum TrimStrings dan ConvertEmptyStringsToNull.
     * Spasi tepi, string kosong dan tipe asli (string vs angka) dipertahankan.
     */
    public function validationData(): array
    {
        $data = json_decode($this->getContent(), true, 64);

        return is_array($data) ? $data : [];
    }

    public function rules(): array
    {
        return ['data' => ['required', 'array'], 'data.ref_id' => ['required', 'string', 'max:100']];
    }

    /** Data pemasok dari badan mentah yang sama dengan yang diverifikasi HMAC. */
    public function rawData(): array
    {
        return $this->validationData()['data'];
    }
}
