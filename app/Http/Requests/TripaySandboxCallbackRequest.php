<?php

namespace App\Http\Requests;

use App\Services\Deposits\TripaySandboxGateway;

final class TripaySandboxCallbackRequest extends TripayCallbackRequest
{
    public function authorize(): bool
    {
        return TripaySandboxGateway::configured()
            && $this->validSignature(config('h2h.tripay_sandbox.private_key'));
    }
}
