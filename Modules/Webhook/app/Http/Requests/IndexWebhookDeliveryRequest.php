<?php

namespace Modules\Webhook\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Webhook\Enums\WebhookDeliveryStatus;
use Modules\Webhook\Enums\WebhookEvent;

class IndexWebhookDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'tenantId' => ['nullable', 'uuid'],
            'paymentId' => ['nullable', 'uuid'],
            'status' => ['nullable', 'string', Rule::in(array_column(WebhookDeliveryStatus::cases(), 'value'))],
            'event' => ['nullable', 'string', Rule::in(array_column(WebhookEvent::cases(), 'value'))],
            'search' => ['nullable', 'string'],
            'sortField' => ['nullable', 'string', 'in:createdAt,updatedAt,attemptCount,status'],
            'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
        ];
    }
}
