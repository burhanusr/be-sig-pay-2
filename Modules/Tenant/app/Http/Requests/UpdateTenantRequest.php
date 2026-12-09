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
            'environment' => ['sometimes', 'required', 'string', 'in:sandbox,production'],
            'paymentGatewayId' => ['sometimes', 'required', 'uuid'],
            'webhookUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'resultUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'cancelUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
        ];
    }
}
