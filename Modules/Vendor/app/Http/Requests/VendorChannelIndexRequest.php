<?php

namespace Modules\Vendor\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VendorChannelIndexRequest extends FormRequest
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
            'sortField' => ['nullable', 'string', 'in:vendorChannelCode,minAmount,maxAmount,defaultExpiryMinutes,supportsCancel,isActive,createdAt'],
            'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
            'vendorId' => ['nullable', 'uuid'],
            'paymentChannelId' => ['nullable', 'uuid'],
            'isActive' => ['nullable', 'boolean'],
        ];
    }
}
