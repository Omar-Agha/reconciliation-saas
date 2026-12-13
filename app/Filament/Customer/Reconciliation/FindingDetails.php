<?php

declare(strict_types=1);

namespace App\Filament\Customer\Reconciliation;

use App\Modules\Reconciliation\Matching\CandidateProof;
use App\Modules\Reconciliation\Matching\CompetitorBlocker;
use App\Modules\Reconciliation\Matching\SearchState;
use stdClass;

final readonly class FindingDetails
{
    /** @var list<string> */
    public array $messages;

    public CandidateProof $proof;

    public function __construct(stdClass $finding)
    {
        $this->proof = CandidateProof::fromRow($finding);
        $this->messages = match ($finding->outcome) {
            'accepted' => ['proof_accepted'],
            'discrepancy' => ['proof_discrepancy'],
            'already_reconciled' => ['proof_previously_reconciled'],
            'eligibility_changed', 'required_reference_changed', 'allocation_unavailable' => ['proof_withheld_'.$finding->outcome],
            'search_incomplete' => [$finding->reciprocal_incomplete ? 'proof_reciprocal_incomplete' : 'proof_incomplete'],
            'ambiguous' => [match (true) {
                $finding->reference_ambiguous => 'proof_ambiguous_reference',
                $this->proof->degree > 1 => 'proof_competitors',
                $finding->blockers !== 0 => 'proof_competitor_blocked',
                default => 'proof_reciprocal_ambiguous',
            }],
            'unmatched' => [match (true) {
                in_array(CompetitorBlocker::OutsideReportingScope, $this->proof->reasons(), true) => 'outside_period',
                $finding->reference_value === null => 'proof_missing_reference',
                default => 'proof_no_compatible_counterpart',
            }],
            'ineligible' => ['proof_ineligible'],
            default => ['proof_proposal'],
        };
    }

    public function completeSample(): bool
    {
        return $this->proof->state === SearchState::Complete && $this->proof->degree === count($this->proof->samples);
    }
}
