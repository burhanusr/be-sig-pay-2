<?php

namespace Modules\Payment\Enums;

enum GatewayWebhookProcessingStatus: string
{
    case PROCESSED = 'PROCESSED';
    case IGNORED = 'IGNORED';
    case DUPLICATE = 'DUPLICATE';
    case FAILED = 'FAILED';
}
