<?php

namespace Modules\Webhook\Enums;

enum WebhookDeliveryStatus: string
{
    case PENDING = 'PENDING';
    case SUCCESS = 'SUCCESS';
    case FAILED = 'FAILED';
}
