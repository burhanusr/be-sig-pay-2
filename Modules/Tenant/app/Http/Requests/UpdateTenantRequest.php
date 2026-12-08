<?php

namespace Modules\Tenant\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'sandboxVendorAccountId' => ['sometimes', 'nullable', 'uuid'],
            'prodVendorAccountId' => ['sometimes', 'nullable', 'uuid'],
            'sandboxWebhookUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'prodWebhookUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'sandboxDefaultRedirectUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'prodDefaultRedirectUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
        ];
    }
}
