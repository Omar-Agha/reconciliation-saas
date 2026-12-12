<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Matching;

use App\Models\User;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Queries\HistoricalReferenceCandidates;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/** @internal Structural candidates for the current authorized run page. */
final readonly class CandidateSearch
{
    public function __construct(private HistoricalReferenceCandidates $historical) {}

    /** @param list<stdClass> $inputs @return array<int, CandidateProof> */
    public function find(User $actor, ReconciliationRun $run, RunSide $side, MatchingPolicy $policy, array $inputs): array
    {
        $oppositeSource = $side === RunSide::Left ? $run->right_source_id : $run->left_source_id;
        $probes = [];
        foreach ($inputs as $input) {
            if ($input->reference_value === null || $input->direction === null) {
                continue;
            }

            $direction = TransactionDirection::from($input->direction);
            $directions = [];
            foreach (TransactionDirection::cases() as $opposite) {
                [$left, $right] = $side === RunSide::Left ? [$direction, $opposite] : [$opposite, $direction];
                if ($policy->allowsDirections($left, $right)) {
                    $directions[] = $opposite->value;
                }
            }
            if ($directions === []) {
                continue;
            }
            $date = new DateTimeImmutable($input->civil_date, new DateTimeZone('UTC'));
            $distance = $policy->maxForwardDays;
            $earliest = new DateTimeImmutable('0001-01-01', $date->getTimezone());
            $latest = new DateTimeImmutable('9999-12-31', $date->getTimezone());
            $probes[] = [
                'endpoint' => $input->transaction_id, 'reference' => $input->reference_value,
                'currency' => $input->currency_code, 'scale' => $input->currency_scale,
                'from' => ($side === RunSide::Left ? $date : max($earliest, $date->modify("-{$distance} days")))->format('Y-m-d'),
                'through' => ($side === RunSide::Right ? $date : min($latest, $date->modify("+{$distance} days")))->format('Y-m-d'),
                'directions' => $directions,
            ];
        }

        $candidates = $this->historical->search($actor, $run->publishedBoundary(), $oppositeSource, $probes);
        if (array_diff(array_column($probes, 'endpoint'), array_keys($candidates)) !== []) {
            throw new LogicException('Incomplete historical reference probe response.');
        }
        $ids = array_unique(array_merge(...array_column($candidates, 'ids')));
        $captured = $ids === [] ? collect() : DB::table('reconciliation_run_records')
            ->where('organization_id', $run->organization_id)->where('run_id', $run->id)
            ->where('source_id', $oppositeSource)->whereIntegerInRaw('transaction_id', $ids)
            ->get(['transaction_id', 'ineligibility_mask', 'allocation_available', 'reference_ambiguous'])
            ->keyBy('transaction_id');

        $proofs = [];
        foreach ($inputs as $input) {
            $result = $candidates[$input->transaction_id] ?? ['ids' => [], 'evidenceLimited' => false];
            $competitors = $result['ids'];
            $state = match (true) {
                $input->reference_ambiguous => SearchState::AmbiguousReference,
                count($competitors) === HistoricalReferenceCandidates::SENTINEL => SearchState::Overflow,
                $result['evidenceLimited'] => SearchState::EvidenceLimited,
                default => SearchState::Complete,
            };

            $blockers = 0;
            foreach ($competitors as $id) {
                $other = $captured->get($id);
                if ($other === null) {
                    $blockers |= CompetitorBlocker::OutsideReportingScope->value;

                    continue;
                }
                $blockers |= $other->ineligibility_mask === 0 ? 0 : CompetitorBlocker::Ineligible->value;
                $blockers |= $other->allocation_available ? 0 : CompetitorBlocker::Allocated->value;
                $blockers |= $other->reference_ambiguous ? CompetitorBlocker::AmbiguousReference->value : 0;
            }

            $proofs[$input->transaction_id] = new CandidateProof($state,
                $state === SearchState::Complete ? count($competitors) : null, array_slice($competitors, 0, 3), $blockers);
        }

        return $proofs;
    }
}
