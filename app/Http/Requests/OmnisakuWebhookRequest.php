<?php

namespace App\Http\Requests;

use App\Services\Suppliers\OmnisakuDriver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OmnisakuWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $raw = $this->getContent();
        abort_if(strlen($raw) > 8192, 422);
        abort_unless(OmnisakuDriver::verifyNotification($raw, (string) $this->header('X-Omnisaku-Signature')), 401);
        abort_unless($this->isJson() && ! $this->query->count(), 422);
        $data = $this->validationData();
        abort_if(! $data || array_diff(array_keys($data), ['id', 'event', 'environment', 'channel', 'sent_at', 'data']), 422);
        $time = $data['sent_at'] ?? null;
        $now = now()->timestamp;
        abort_unless(is_int($time) && $time >= $now - 300 && $time <= $now + 300, 401);

        return true;
    }

    public function validationData(): array
    {
        $body = json_decode($this->getContent(), true, 8);

        return is_array($body) ? $body : [];
    }

    public function rules(): array
    {
        $input = $this->validationData();
        $integer = function ($key, $value, $fail) {
            if (! is_int($value) || $value < 0) {
                $fail('Nominal tidak valid.');
            }
        };
        $boolean = function ($key, $value, $fail) {
            if (! is_bool($value)) {
                $fail('Penanda tidak valid.');
            }
        };

        return [
            'id' => ['required', 'uuid'], 'event' => ['required', 'string', Rule::in(['webhook.test', 'order.updated', 'catalog.updated'])],
            'environment' => ['required', 'string', 'in:live'], 'channel' => ['required', 'string', 'in:h2h,digital'],
            ...match ($input['event'] ?? null) {
                'webhook.test' => ['data' => ['required', 'array:test'], 'data.test' => ['required', $boolean, 'accepted']],
                'catalog.updated' => [
                    'data' => ['required', 'array:version,total'], 'data.version' => ['required', 'string', 'max:128'],
                    'data.total' => ['required', $integer],
                ],
                'order.updated' => [
                    'data' => ['required', 'array:reference,ref_id,status,refunded,refunded_amount_idr'],
                    'data.reference' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,100}\z/'],
                    'data.ref_id' => ['required', 'string', 'max:100'],
                    'data.status' => ['required', 'string', 'in:pending,processing,partial,success,failed'],
                    'data.refunded' => ['required', $boolean], 'data.refunded_amount_idr' => ['required', $integer],
                ],
                default => [],
            },
        ];
    }
}
