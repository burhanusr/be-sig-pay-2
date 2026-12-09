<?php

namespace Modules\Tenant\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IndexTenantRequest extends FormRequest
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
            'environment' => ['nullable', 'string', 'in:sandbox,production'],
            'paymentGatewayId' => ['nullable', 'uuid'],
            'sortField' => ['nullable', 'string', 'in:name,appId,environment,createdAt,updatedAt,isActive'],
            'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
            'isActive' => ['nullable', 'boolean'],
        ];
    }
}
