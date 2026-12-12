<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Financial;

use App\Modules\Reconciliation\Runs\CapturedInput;
use App\Modules\Transactions\Queries\CurrentParticipantEvidence;
use App\Modules\Transactions\Queries\RequiredReferenceState;

final readonly class ApplyDecision
{
    public ApplyDisposition $disposition;

    public function __construct(
        public StagedProposal $proposal,
        public CurrentParticipantEvidence $left,
        public CurrentParticipantEvidence $right,
        public ?int $leftClaim,
        public ?int $rightClaim,
    ) {
        $this->disposition = match (true) {
            $left->holds !== [] || $right->holds !== [] => ApplyDisposition::EligibilityChanged,
            $left->referenceState !== RequiredReferenceState::Valid
                || $right->referenceState !== RequiredReferenceState::Valid => ApplyDisposition::RequiredReferenceChanged,
            $leftClaim !== null || $rightClaim !== null => ApplyDisposition::AllocationUnavailable,
            default => ApplyDisposition::Accepted,
        };
    }

    /** @return array{left:array<string, int|string|null>,right:array<string, int|string|null>} */
    public function evidence(): array
    {
        return [
            'left' => $this->checked($this->left, $this->leftClaim),
            'right' => $this->checked($this->right, $this->rightClaim),
        ];
    }

    /** @return array<string, int|string|null> */
    private function checked(CurrentParticipantEvidence $evidence, ?int $matchId): array
    {
        return [
            'hold_mask' => CapturedInput::reasonMask($evidence->holds),
            'conflict_id' => $evidence->conflictObservationId,
            'rejection_id' => $evidence->rejectionObservationId,
            'reference_state' => $evidence->referenceState->value,
            'reference_observation_id' => $evidence->referenceObservationId,
            'other_reference_observation_id' => $evidence->otherReferenceObservationId,
            'competing_match_id' => $matchId,
        ];
    }
}
