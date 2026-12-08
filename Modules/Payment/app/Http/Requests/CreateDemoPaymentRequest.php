<?php

namespace Modules\Payment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateDemoPaymentRequest extends FormRequest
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
            'tenantId' => ['required', 'uuid'],
            'amount' => ['required', 'integer', 'min:1'],
            'externalOrderId' => ['nullable', 'string', 'max:120'],
            'paymentChannel' => ['nullable', 'string', 'max:64'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['nullable', 'string', 'max:255'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer.phone' => ['nullable', 'string', 'max:50'],
            'redirectUrl' => ['nullable', 'url', 'max:500'],
        ];
    }
}
