<?php

namespace Modules\Payment\Enums;

enum PaymentStatus: string
{
    case PENDING = 'PENDING';
    case PROCESSING = 'PROCESSING';
    case PAID = 'PAID';
    case FAILED = 'FAILED';
    case EXPIRED = 'EXPIRED';
    case CANCELLED = 'CANCELLED';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::PAID, self::FAILED, self::EXPIRED, self::CANCELLED => true,
            self::PENDING, self::PROCESSING => false,
        };
    }
}
