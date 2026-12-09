<?php

namespace Modules\Payment\Enums;

enum PaymentStatus: string
{
    case PENDING = 'PENDING';
    case PAID = 'PAID';
    case EXPIRED = 'EXPIRED';
    case CANCELLED = 'CANCELLED';
    case FAILED = 'FAILED';
    case REFUNDED = 'REFUNDED';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::PAID, self::EXPIRED, self::CANCELLED, self::FAILED, self::REFUNDED => true,
            self::PENDING => false,
        };
    }
}
