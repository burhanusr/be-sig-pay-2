<?php

namespace Modules\Vendor\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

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
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string'],
            'sortField' => ['nullable', 'string', 'in:name,code,sortOrder,createdAt,isActive'],
            'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
            'paymentMethodId' => ['nullable', 'uuid'],
            'isActive' => ['nullable', 'boolean'],
        ];
    }
}
