<?php

namespace Modules\Payment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreatePaymentRequest extends FormRequest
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
            'externalOrderId' => ['required', 'string', 'max:128'],
            'amount' => ['required', 'integer', 'min:1'],
            'currency' => ['sometimes', 'string', 'in:IDR'],
            'paymentChannel' => ['sometimes', 'nullable', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'redirectUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:255'],
            'customer.email' => ['required', 'email', 'max:255'],
            'customer.phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
