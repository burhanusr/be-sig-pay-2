<?php

namespace Modules\Payment\Enums;

enum PaymentAnomalyFlag: string
{
    case DUPLICATE_PAYMENT = 'DUPLICATE_PAYMENT';
    case LATE_PAYMENT = 'LATE_PAYMENT';
}
