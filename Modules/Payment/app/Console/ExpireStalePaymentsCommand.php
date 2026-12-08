<?php

namespace Modules\Payment\Console;

use Illuminate\Console\Command;
use Modules\Payment\Services\ReconciliationService;

class ExpireStalePaymentsCommand extends Command
{
    protected $signature = 'payments:expire-stale';

    protected $description = 'Expire stale pending payments and their remaining pending attempts';

    public function handle(ReconciliationService $reconciliationService): int
    {
        $count = $reconciliationService->expireStalePayments();

        $this->info("Expired {$count} stale payment(s).");

        return self::SUCCESS;
    }
}
