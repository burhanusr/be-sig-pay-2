<?php

namespace Modules\Vendor\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateVendorChannelRequest extends FormRequest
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
            'minAmount' => ['required', 'integer', 'min:0'],
            'maxAmount' => ['nullable', 'integer', 'gte:minAmount'],
            'defaultExpiryMinutes' => ['required', 'integer', 'min:1'],
            'supportsCancel' => ['required', 'boolean'],
        ];
    }
}
