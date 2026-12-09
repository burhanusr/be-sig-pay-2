<?php

namespace Modules\Gateway\Enums;

enum PaymentChannelCategory: string
{
    case VA = 'VA';
    case QRIS = 'QRIS';
    case EWALLET = 'EWALLET';
    case OTC = 'OTC';
    case CARD = 'CARD';
    case IB = 'IB';
    case BNPL = 'BNPL';
}
