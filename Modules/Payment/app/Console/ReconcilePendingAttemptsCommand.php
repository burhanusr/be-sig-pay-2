<?php

namespace Modules\Payment\Console;

use Illuminate\Console\Command;
use Modules\Payment\Services\ReconciliationService;

class ReconcilePendingAttemptsCommand extends Command
{
    protected $signature = 'payments:reconcile-pending';

    protected $description = 'Reconcile pending payment attempts against external payment gateway status APIs';

    public function handle(ReconciliationService $reconciliationService): int
    {
        $count = $reconciliationService->reconcilePendingAttempts();

        $this->info("Reconciled {$count} pending payment attempt(s).");

        return self::SUCCESS;
    }
}
