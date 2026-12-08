<?php

namespace Modules\Webhook\Enums;

use Modules\Payment\Enums\PaymentStatus;

enum WebhookEvent: string
{
    case PAYMENT_PAID = 'payment.paid';
    case PAYMENT_EXPIRED = 'payment.expired';
    case PAYMENT_CANCELLED = 'payment.cancelled';
    case PAYMENT_FAILED = 'payment.failed';

    public static function fromPaymentStatus(PaymentStatus $status): ?self
    {
        return match ($status) {
            PaymentStatus::PAID => self::PAYMENT_PAID,
            PaymentStatus::EXPIRED => self::PAYMENT_EXPIRED,
            PaymentStatus::CANCELLED => self::PAYMENT_CANCELLED,
            PaymentStatus::FAILED => self::PAYMENT_FAILED,
            default => null,
        };
    }
}
