<?php

namespace Modules\Payment\Enums;

enum CallbackProcessingStatus: string
{
    case RECEIVED = 'RECEIVED';
    case PROCESSED = 'PROCESSED';
    case IGNORED = 'IGNORED';
    case DUPLICATE = 'DUPLICATE';
    case FAILED = 'FAILED';
}
