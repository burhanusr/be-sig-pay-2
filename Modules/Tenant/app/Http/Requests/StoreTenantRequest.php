<?php

namespace Modules\Tenant\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTenantRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:150'],
            'appId' => [
                'nullable',
                'string',
                'max:64',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('tenants', 'app_id'),
            ],
            'environment' => ['required', 'string', 'in:sandbox,production'],
            'paymentGatewayId' => ['required', 'uuid'],
            'webhookUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'resultUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'cancelUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'isActive' => ['nullable', 'boolean'],
        ];
    }
}
