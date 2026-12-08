<?php

namespace Modules\Vendor\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\Vendor;

class StoreVendorAccountRequest extends FormRequest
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
        $rules = [
            'vendorId' => ['required', 'uuid', 'exists:vendors,id'],
            'name' => ['required', 'string', 'max:150'],
            'environment' => ['required', 'string', Rule::enum(VendorEnvironment::class)],
            'credentials' => ['nullable', 'array'],
            'isActive' => ['nullable', 'boolean'],
        ];

        $vendor = $this->resolveVendor();

        if ($vendor?->code === VendorCode::E2PAY_FIUU) {
            $rules['credentials'] = ['required', 'array'];
            $rules['credentials.merchantId'] = ['required', 'string', 'min:1'];
            $rules['credentials.verifyKey'] = ['required', 'string', 'min:1'];
            $rules['credentials.secretKey'] = ['required', 'string', 'min:1'];
            $rules['credentials.paymentBaseUrl'] = ['nullable', 'url'];
            $rules['credentials.apiBaseUrl'] = ['nullable', 'url'];
            $rules['credentials.extendedVcode'] = ['nullable', 'boolean'];
        } elseif ($vendor?->code === VendorCode::SIMULATOR) {
            $rules['credentials.webhookSecret'] = ['nullable', 'string'];
        }

        return $rules;
    }

    private function resolveVendor(): ?Vendor
    {
        $vendorId = $this->input('vendorId');

        if (! is_string($vendorId) || ! Str::isUuid($vendorId)) {
            return null;
        }

        return Vendor::query()->find($vendorId);
    }
}
