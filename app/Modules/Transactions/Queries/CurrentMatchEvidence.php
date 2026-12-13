<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;

/** Bounded current evidence for a member-authorized pair. Apply must hold the source publication locks. */
final readonly class CurrentMatchEvidence
{
    public function __construct(
        private PublishedInputs $inputs,
        private PublishedEligibility $eligibility,
    ) {}

    /**
     * @param  list<array{source:int,transaction:int,reference:string}>  $participants
     * @return array{boundary:PublishedInputBoundary,participants:array<int, CurrentParticipantEvidence>}
     */
    public function check(User $actor, int $firstSource, int $secondSource, array $participants): array
    {
        if (count($participants) > 64 || count(array_unique(array_column($participants, 'transaction'))) !== count($participants)) {
            throw new InvalidArgumentException('Invalid current evidence batch.');
        }
        $boundary = $this->inputs->capture($actor, $firstSource, $secondSource);
        $byProbe = $this->checkAtBoundary($boundary, $participants);
        $byTransaction = [];
        foreach ($byProbe as $key => $evidence) {
            $byTransaction[$participants[$key]['transaction']] = $evidence;
        }

        return ['boundary' => $boundary, 'participants' => $byTransaction];
    }

    /**
     * Read a customer page with several source pairs or different purpose-specific references to the same transaction.
     *
     * @param  list<array{source:int,transaction:int,reference:string}>  $participants
     * @return array<int,CurrentParticipantEvidence>
     */
    public function checkPage(User $actor, array $participants): array
    {
        if (count($participants) > 64) {
            throw new InvalidArgumentException('Invalid current evidence batch.');
        }
        if ($participants === []) {
            return [];
        }

        return $this->checkAtBoundary($this->inputs->captureSources($actor, array_column($participants, 'source')), $participants);
    }

    /**
     * @param  list<array{source:int,transaction:int,reference:string}>  $participants
     * @return array<int,CurrentParticipantEvidence>
     */
    private function checkAtBoundary(PublishedInputBoundary $boundary, array $participants): array
    {
        $probes = [];
        foreach ($participants as $index => $item) {
            $cutoff = $boundary->sourceSequences[$item['source']] ?? throw new InvalidArgumentException('Invalid current evidence source.');
            $probes[] = [...$item, 'cutoff' => $cutoff, 'probe' => $index];
        }

        $result = [];
        if ($probes === []) {
            return $result;
        }
        $cutoff = static fn (Builder $query): Builder => $query->whereColumn('e.source_sequence', '<=', 'p.cutoff')
            ->select('o.id')->orderBy('o.id')->limit(1);
        $conflict = $cutoff($this->eligibility->canonicalConflicts($boundary->organizationId));
        $rejection = $cutoff($this->eligibility->canonicalRejections($boundary->organizationId));

        try {
            $rows = DB::query()->fromRaw('jsonb_to_recordset(?::jsonb) AS p(source bigint, transaction bigint, reference text, cutoff bigint, probe integer)',
                [json_encode($probes, JSON_THROW_ON_ERROR)])
                ->leftJoinLateral(DB::table('financial_transactions as f')
                    ->join('normalization_executions as e', fn (JoinClause $join): JoinClause => $join
                        ->on('e.organization_id', 'f.organization_id')->on('e.data_source_id', 'f.data_source_id')
                        ->on('e.id', 'f.created_in_execution_id'))
                    ->where('f.organization_id', $boundary->organizationId)
                    ->whereColumn('f.data_source_id', 'p.source')->whereColumn('f.id', 'p.transaction')
                    ->whereColumn('e.source_sequence', '<=', 'p.cutoff')
                    ->whereIn('e.status', NormalizationStatus::PUBLISHED)
                    ->select('f.id', 'f.organization_id', 'f.data_source_id', 'f.amount_minor', 'f.stable_external_id')->offset(0),
                    'financial_transactions')
                ->selectRaw('p.probe, financial_transactions.id AS canonical_id,
                    financial_transactions.amount_minor = 0 AS zero_amount,
                    financial_transactions.stable_external_id IS NULL AS row_identity')
                ->selectSub($conflict, 'conflict_id')->selectSub($rejection, 'rejection_id')
                ->leftJoinLateral(DB::query()->fromRaw(<<<'SQL'
                    (
                        SELECT DISTINCT ON (o.reference) o.reference, o.id
                        FROM (
                            SELECT o.reference, o.id
                            FROM transaction_observations o JOIN normalization_executions e
                              ON (e.organization_id,e.data_source_id,e.id) =
                                 (o.organization_id,o.data_source_id,o.normalization_execution_id)
                            WHERE (o.organization_id,o.data_source_id,o.financial_transaction_id) =
                                  (financial_transactions.organization_id,p.source,financial_transactions.id)
                              AND o.outcome IN ('materialized','observed') AND o.reference IS NOT NULL
                              AND e.status IN ('completed','completed_with_issues') AND e.source_sequence <= p.cutoff
                            OFFSET 0
                        ) o ORDER BY o.reference,o.id LIMIT 2
                    ) evidence
                    SQL)->selectRaw('array_agg(evidence.id ORDER BY evidence.id) AS witnesses,
                        count(*) AS reference_count, bool_and(evidence.reference = p.reference COLLATE "C") AS required_seen'), 'refs')
                ->addSelect('refs.reference_count', 'refs.required_seen')
                ->selectRaw('refs.witnesses[1] AS witness, refs.witnesses[2] AS other_witness')->get();
        } catch (PDOException $failure) {
            throw NormalizationStorageException::fromDatabase($failure);
        }

        foreach ($rows as $row) {
            $holds = array_values(array_filter([
                $row->conflict_id === null ? null : EligibilityReason::PublishedConflict,
                $row->rejection_id === null ? null : EligibilityReason::PublishedTrustedKeyRejection,
                $row->zero_amount ? EligibilityReason::ZeroAmount : null,
                $row->canonical_id !== null && $row->row_identity ? EligibilityReason::RowIdentity : null,
            ]));
            $state = match (true) {
                $row->canonical_id === null => RequiredReferenceState::Inconsistent,
                $row->reference_count > 1 => RequiredReferenceState::Ambiguous,
                $row->required_seen === true => RequiredReferenceState::Valid,
                default => RequiredReferenceState::Unavailable,
            };
            $result[$row->probe] = new CurrentParticipantEvidence(
                $holds, $row->conflict_id, $row->rejection_id, $state, $row->witness, $row->other_witness,
            );
        }

        return $result;
    }
}
