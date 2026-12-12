<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Console;

use App\Modules\Reconciliation\Execution\DispatchReconciliation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DispatchPendingReconciliations extends Command
{
    protected $signature = 'reconciliation:dispatch-pending';

    protected $description = 'Recover expired reconciliation claims and deliver due runs';

    public function handle(DispatchReconciliation $dispatcher): int
    {
        try {
            $result = $dispatcher->sweep();
        } catch (Throwable) {
            Log::warning('reconciliation.recovery_scan_unavailable');
            $this->error('Could not read due reconciliation runs.');

            return self::FAILURE;
        }
        $this->info("Reconciliation recovery considered {$result['considered']}, reserved {$result['reserved']}, errors {$result['errors']}.");

        return $result['errors'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
