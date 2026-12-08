<?php

namespace Modules\Vendor\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Modules\Vendor\Enums\VendorCode;
use Modules\Vendor\Models\VendorAccount;

class UpdateVendorAccountRequest extends FormRequest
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
            'vendorId' => ['prohibited'],
            'environment' => ['prohibited'],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'credentials' => ['sometimes', 'array'],
            'isActive' => ['sometimes', 'boolean'],
        ];

        $vendorAccount = $this->resolveVendorAccount();

        if ($vendorAccount?->vendor?->code === VendorCode::E2PAY_FIUU) {
            $rules['credentials.merchantId'] = ['sometimes', 'required', 'string', 'min:1'];
            $rules['credentials.verifyKey'] = ['sometimes', 'required', 'string', 'min:1'];
            $rules['credentials.secretKey'] = ['sometimes', 'required', 'string', 'min:1'];
            $rules['credentials.paymentBaseUrl'] = ['sometimes', 'nullable', 'url'];
            $rules['credentials.apiBaseUrl'] = ['sometimes', 'nullable', 'url'];
            $rules['credentials.extendedVcode'] = ['sometimes', 'nullable', 'boolean'];
        } elseif ($vendorAccount?->vendor?->code === VendorCode::SIMULATOR) {
            $rules['credentials.webhookSecret'] = ['sometimes', 'nullable', 'string'];
        }

        return $rules;
    }

    private function resolveVendorAccount(): ?VendorAccount
    {
        $accountId = $this->route('id');

        if (! is_string($accountId) || ! Str::isUuid($accountId)) {
            return null;
        }

        return VendorAccount::query()->with('vendor')->find($accountId);
    }
}
