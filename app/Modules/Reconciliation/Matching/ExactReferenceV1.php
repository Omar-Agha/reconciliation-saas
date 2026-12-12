<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Matching;

use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Runs\RunSide;
use LogicException;

final class ExactReferenceV1
{
    /** @return array{outcome:FindingOutcome,delta_minor:?string,reciprocal_incomplete:bool} */
    public function evaluate(
        MatchingPolicy $policy,
        MatchingRecord $record,
        CandidateProof $proof,
        ?MatchingRecord $opposite,
        ?CandidateProof $reciprocal,
    ): array {
        if ($record->ineligible) {
            return $this->result(FindingOutcome::Ineligible);
        }
        if (! $record->available) {
            return $this->result(FindingOutcome::AlreadyReconciled);
        }
        if ($record->referenceAmbiguous) {
            return $this->result(FindingOutcome::Ambiguous);
        }
        if ($proof->state !== SearchState::Complete) {
            return $this->result(FindingOutcome::SearchIncomplete);
        }
        if ($proof->degree === 0) {
            return $this->result(FindingOutcome::Unmatched);
        }
        if ($proof->degree !== 1) {
            return $this->result(FindingOutcome::Ambiguous);
        }
        if ($proof->blockers !== 0) {
            return $this->result($proof->blockers === CompetitorBlocker::OutsideReportingScope->value
                ? FindingOutcome::Unmatched : FindingOutcome::Ambiguous);
        }
        if ($opposite === null || $reciprocal === null || $proof->sole() !== $opposite->id) {
            throw new LogicException('A complete in-scope sole candidate requires the other side of the sealed search.');
        }
        if ($reciprocal->state !== SearchState::Complete) {
            return $this->result(FindingOutcome::SearchIncomplete, reciprocalIncomplete: true);
        }
        if ($reciprocal->sole() !== $record->id || $reciprocal->blockers !== 0) {
            return $this->result(FindingOutcome::Ambiguous);
        }

        [$left, $right] = $record->side === RunSide::Left ? [$record, $opposite] : [$opposite, $record];
        if ($left->side !== RunSide::Left || $right->side !== RunSide::Right || $opposite->ineligible || ! $opposite->available
            || $left->reference === null || $left->reference !== $right->reference || $opposite->referenceAmbiguous
            || $left->direction === null || $right->direction === null || ! $policy->allowsDirections($left->direction, $right->direction)
            || ! $policy->allowsCivilDates($left->date, $right->date)) {
            throw new LogicException('Reciprocal proof disagrees with the captured reference policy.');
        }

        $difference = $right->amount->subtract($left->amount);
        if ($difference->isZero()) {
            return $this->result(FindingOutcome::Proposal);
        }

        return $this->result(FindingOutcome::Discrepancy,
            $record->side === RunSide::Left ? (string) $difference->minorUnits() : null);
    }

    /** @return array{outcome:FindingOutcome,delta_minor:?string,reciprocal_incomplete:bool} */
    private function result(FindingOutcome $outcome, ?string $delta = null, bool $reciprocalIncomplete = false): array
    {
        return ['outcome' => $outcome, 'delta_minor' => $delta, 'reciprocal_incomplete' => $reciprocalIncomplete];
    }
}
