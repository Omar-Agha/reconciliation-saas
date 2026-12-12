<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Jobs;

use App\Modules\Reconciliation\Execution\ExecutionTiming;
use App\Modules\Reconciliation\Execution\RunReconciliationSlice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ExecuteReconciliationRun implements ShouldQueue
{
    use Queueable;

    public int $timeout = ExecutionTiming::JOB_TIMEOUT_SECONDS;

    public int $tries = 1;

    public function __construct(
        public readonly int $organizationId,
        public readonly int $runId,
        public readonly int $revision,
        public readonly string $deliveryId,
    ) {
        $this->afterCommit();
    }

    public function handle(RunReconciliationSlice $worker): void
    {
        $worker->execute($this->organizationId, $this->runId, $this->revision, $this->deliveryId);
    }
}
