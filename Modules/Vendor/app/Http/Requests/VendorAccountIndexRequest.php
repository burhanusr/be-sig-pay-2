<?php

namespace Modules\Vendor\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Vendor\Enums\VendorEnvironment;

class VendorAccountIndexRequest extends FormRequest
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
            'sortField' => ['nullable', 'string', 'in:name,environment,createdAt,isActive'],
            'sortDirection' => ['nullable', 'string', 'in:asc,desc'],
            'vendorId' => ['nullable', 'uuid'],
            'environment' => ['nullable', 'string', Rule::enum(VendorEnvironment::class)],
            'isActive' => ['nullable', 'boolean'],
        ];
    }
}
