<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Execution;

final readonly class ExecutionPage
{
    public function __construct(public ExecutionClaim $claim, public ProcessingStage $stage, public int $progress) {}
}
