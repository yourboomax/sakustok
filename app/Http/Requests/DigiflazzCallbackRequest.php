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

    public function rules(): array
    {
        return ['data' => ['required', 'array'], 'data.ref_id' => ['required', 'string', 'max:100']];
    }
}
