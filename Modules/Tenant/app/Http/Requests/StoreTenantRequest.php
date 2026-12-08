<?php

namespace Modules\Tenant\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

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
            'appId' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'unique:tenants,app_id'],
            'sandboxVendorAccountId' => ['nullable', 'uuid'],
            'prodVendorAccountId' => ['nullable', 'uuid'],
            'sandboxWebhookUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'prodWebhookUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'sandboxDefaultRedirectUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'prodDefaultRedirectUrl' => ['nullable', 'string', 'max:2048', 'url:http,https'],
            'isActive' => ['nullable', 'boolean'],
        ];
    }
}
