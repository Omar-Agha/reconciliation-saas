<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\Reconciliation\Matching\CandidateProof;
use App\Modules\Reconciliation\Matching\FindingOutcome;

final readonly class MatchingFinding
{
    public function __construct(
        public int $transactionId,
        public int $position,
        public int $oppositeSourceId,
        public CandidateProof $proof,
        public bool $referenceMissing,
        public ?FindingOutcome $outcome,
        public bool $reciprocalIncomplete,
        public int $reciprocalBlockers,
        public ?string $deltaMinor,
    ) {}
}
