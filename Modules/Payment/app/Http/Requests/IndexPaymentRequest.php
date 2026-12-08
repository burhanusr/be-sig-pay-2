<?php

namespace Modules\Payment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Vendor\Enums\VendorEnvironment;

class IndexPaymentRequest extends FormRequest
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
            'tenantId' => ['nullable', 'uuid'],
            'environment' => ['nullable', 'string', Rule::in(array_column(VendorEnvironment::cases(), 'value'))],
            'status' => ['nullable', 'string', Rule::in(array_column(PaymentStatus::cases(), 'value'))],
            'anomalyFlag' => ['nullable', 'string', Rule::in(array_column(PaymentAnomalyFlag::cases(), 'value'))],
            'sortField' => ['nullable', 'string', 'in:createdAt,amount,status,paidAt,expiresAt'],
            'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
        ];
    }
}
