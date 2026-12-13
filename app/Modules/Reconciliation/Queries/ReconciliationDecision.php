<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\Transactions\Queries\CurrentParticipantEvidence;
use App\Modules\Transactions\Queries\RequiredReferenceState;

final readonly class ReconciliationDecision
{
    public function __construct(
        public int $id,
        public int $runId,
        public int $left,
        public int $right,
        public string $amountMinor,
        public string $currency,
        public int $scale,
        public int $openedRevision,
        public int $configurationVersionId,
        public int $actorId,
        public string $decidedAt,
        public int $leftCheckedCutoff,
        public int $rightCheckedCutoff,
        public int $leftCapturedReferenceId,
        public int $rightCapturedReferenceId,
        public int $leftCheckedReferenceId,
        public int $rightCheckedReferenceId,
        public ?CurrentParticipantEvidence $leftCurrent,
        public ?CurrentParticipantEvidence $rightCurrent,
        public ?int $leftCurrentCutoff,
        public ?int $rightCurrentCutoff,
        public string $deltaMinor,
    ) {}

    public static function evidenceStatus(?CurrentParticipantEvidence $left, ?CurrentParticipantEvidence $right): string
    {
        foreach ([$left, $right] as $evidence) {
            if ($evidence !== null && ($evidence->holds !== [] || $evidence->referenceState === RequiredReferenceState::Ambiguous)) {
                return 'disputed';
            }
        }
        foreach ([$left, $right] as $evidence) {
            if ($evidence?->referenceState !== RequiredReferenceState::Valid) {
                return 'unavailable';
            }
        }

        return 'clear';
    }

    public function disputed(): bool
    {
        return ($this->leftCurrent->holds ?? []) !== [] || ($this->rightCurrent->holds ?? []) !== [];
    }

    public function requiredReferenceChanged(): bool
    {
        return ($this->leftCurrent->referenceState ?? RequiredReferenceState::Valid) !== RequiredReferenceState::Valid
            || ($this->rightCurrent->referenceState ?? RequiredReferenceState::Valid) !== RequiredReferenceState::Valid;
    }
}
