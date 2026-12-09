<?php

namespace Modules\Payment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Payment\Enums\GatewayWebhookProcessingStatus;

class IndexGatewayWebhookRequest extends FormRequest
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
            'search' => ['nullable', 'string'],
            'gatewayCode' => ['nullable', 'string', 'max:64'],
            'processingStatus' => ['nullable', 'string', Rule::in(array_column(GatewayWebhookProcessingStatus::cases(), 'value'))],
            'signatureValid' => ['nullable', 'boolean'],
            'sortField' => ['nullable', 'string', 'in:createdAt'],
            'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
        ];
    }
}
