<?php

namespace Modules\Vendor\Enums;

enum VendorEnvironment: string
{
    case SANDBOX = 'sandbox';
    case PRODUCTION = 'production';
}
