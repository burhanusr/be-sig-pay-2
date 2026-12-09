<?php

namespace Modules\Payment\Http\Requests;

use Closure;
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
            'paymentChannel' => ['prohibited'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'resultUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'cancelUrl' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'customer' => ['required', 'array'],
            'customer.name' => ['required', 'string', 'max:255'],
            'customer.email' => ['required', 'email', 'max:255'],
            'customer.phone' => [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (!is_string($value) || !preg_match('/^\d{8,14}$/', $value)) {
                        $fail('The customer phone must be 8 to 14 numeric digits.');

                        return;
                    }

                    if ($this->isSequentialOrRepeatedPhone($value)) {
                        $fail('The customer phone must not be a sequential or repeated dummy number.');
                    }
                },
            ],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }

    private function isSequentialOrRepeatedPhone(string $digits): bool
    {
        if (preg_match('/^(\d)\1+$/', $digits) === 1) {
            return true;
        }

        $ascending = '01234567890';
        $descending = '09876543210';
        $length = strlen($digits);

        for ($i = 0; $i <= $length - 6; $i++) {
            $slice = substr($digits, $i, 6);
            if (str_contains($ascending, $slice) || str_contains($descending, $slice)) {
                return true;
            }
        }

        return false;
    }
}
