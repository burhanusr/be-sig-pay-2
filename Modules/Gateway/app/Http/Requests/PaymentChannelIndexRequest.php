<?php

namespace Modules\Gateway\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Gateway\Enums\PaymentChannelCategory;

class PaymentChannelIndexRequest extends FormRequest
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
            'page' => ['sometimes', 'integer', 'min:1'],
            'perPage' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'paymentGatewayId' => ['sometimes', 'nullable', 'uuid'],
            'category' => ['sometimes', 'nullable', Rule::enum(PaymentChannelCategory::class)],
            'isActive' => ['sometimes', 'nullable', 'boolean'],
            'sortField' => ['sometimes', 'string', Rule::in(['sortOrder', 'name', 'code', 'category', 'minAmount', 'isActive', 'createdAt'])],
            'sortDirection' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
        ];
    }
}
