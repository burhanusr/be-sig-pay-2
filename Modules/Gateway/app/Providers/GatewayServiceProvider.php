<?php

namespace Modules\Gateway\Providers;

use Nwidart\Modules\Support\ModuleServiceProvider;

class GatewayServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Gateway';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'gateway';

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        RouteServiceProvider::class,
    ];
}
