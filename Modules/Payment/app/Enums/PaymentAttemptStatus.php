<?php

namespace Modules\Payment\Enums;

enum PaymentAttemptStatus: string
{
    case PENDING = 'PENDING';
    case PAID = 'PAID';
    case FAILED = 'FAILED';
    case EXPIRED = 'EXPIRED';
    case CANCELLED = 'CANCELLED';
    case SUPERSEDED = 'SUPERSEDED';
}
