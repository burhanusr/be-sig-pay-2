<?php

namespace Modules\Payment\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Payment\Console\ExpireStalePaymentsCommand;
use Modules\Payment\Console\ReconcilePendingAttemptsCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class PaymentServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Payment';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'payment';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        ExpireStalePaymentsCommand::class,
        ReconcilePendingAttemptsCommand::class,
    ];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * Health indicators to register with nwidart/laravel-actuator.
     * Each one is registered as "module:payment:{key}".
     *
     * @var array<string, class-string|array{0: class-string, 1?: array<string, mixed>}>
     */
    // protected array $healthIndicators = [];

    /**
     * Define module schedules.
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('payments:expire-stale')->everyMinute();
        $schedule->command('payments:reconcile-pending')->everyFiveMinutes();
    }
}
