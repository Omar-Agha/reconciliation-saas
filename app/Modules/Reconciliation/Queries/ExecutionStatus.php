<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\Reconciliation\Execution\ExecutionFailure;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Execution\ProcessingStage;
use Carbon\CarbonImmutable;

final readonly class ExecutionStatus
{
    public function __construct(
        public RunDetails $run,
        public ExecutionState $state,
        public ?ProcessingStage $processingStage,
        public bool $workerActive,
        public int $revision,
        public int $actorId,
        public int $membershipId,
        public ?ExecutionFailure $failure,
        public int $noProgressFailures,
        public ?CarbonImmutable $retryAt,
        public bool $retryEligible,
        public bool $cancellationAvailable,
        public bool $reportAvailable,
    ) {}

    public function pollsAutomatically(): bool
    {
        return $this->state === ExecutionState::Pending || $this->state === ExecutionState::Processing;
    }
}
