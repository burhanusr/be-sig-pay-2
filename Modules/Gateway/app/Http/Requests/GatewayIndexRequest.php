<?php

namespace Modules\Gateway\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Gateway\Enums\GatewayDriver;

class GatewayIndexRequest extends FormRequest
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
            'driver' => ['sometimes', 'nullable', Rule::enum(GatewayDriver::class)],
            'isActive' => ['sometimes', 'nullable', 'boolean'],
            'sortField' => ['sometimes', 'string', Rule::in(['name', 'code', 'driver', 'isActive', 'createdAt'])],
            'sortDirection' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
        ];
    }
}
