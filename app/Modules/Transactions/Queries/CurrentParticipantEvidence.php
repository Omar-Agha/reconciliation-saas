<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\EligibilityReason;

final readonly class CurrentParticipantEvidence
{
    /** @param list<EligibilityReason> $holds */
    public function __construct(
        public array $holds,
        public ?int $conflictObservationId,
        public ?int $rejectionObservationId,
        public RequiredReferenceState $referenceState,
        public ?int $referenceObservationId,
        public ?int $otherReferenceObservationId,
    ) {}
}
