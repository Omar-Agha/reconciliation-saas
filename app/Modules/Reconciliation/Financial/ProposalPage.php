<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Financial;

use App\Modules\Reconciliation\Matching\CandidateProof;
use App\Modules\Reconciliation\Matching\ExactReferenceV1;
use App\Modules\Reconciliation\Matching\FindingOutcome;
use App\Modules\Reconciliation\Matching\MatchingRecord;
use App\Modules\Reconciliation\Models\ConfigurationVersion;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Transactions\Money\CurrencyCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Rehydrate and verify the exact next page of sealed reciprocal proposals. */
final readonly class ProposalPage
{
    public const int SIZE = 32;

    public function __construct(private ExactReferenceV1 $evaluator, private CurrencyCatalog $currencies) {}

    /** @return list<StagedProposal> */
    public function read(ReconciliationRun $run, int $through): array
    {
        $rows = DB::select(<<<'SQL'
            WITH page AS MATERIALIZED (
                SELECT f.organization_id, f.run_id, f.transaction_id AS anchor, f.sole_transaction_id AS counterpart, f.position
                FROM reconciliation_run_findings f
                WHERE (f.organization_id,f.run_id,f.side) = (?,?,'left') AND f.position > ? AND f.position <= ?
                  AND f.outcome = 'proposal'
            )
            SELECT page.position, f.outcome, i.*, e.catalog_version, f.search_state, f.degree, f.blockers,
                to_json(f.sample_ids) AS samples_json
            FROM page
            CROSS JOIN LATERAL (VALUES (page.anchor), (page.counterpart)) ids(id)
            JOIN LATERAL (
                SELECT f.outcome,f.search_state,f.degree,f.blockers,f.sample_ids FROM reconciliation_run_findings f
                WHERE (f.organization_id,f.run_id,f.transaction_id) = (page.organization_id,page.run_id,ids.id) OFFSET 0
            ) f ON true
            JOIN LATERAL (
                SELECT i.* FROM reconciliation_run_records i
                WHERE (i.organization_id,i.run_id,i.transaction_id) = (page.organization_id,page.run_id,ids.id) OFFSET 0
            ) i ON true
            JOIN LATERAL (
                SELECT e.catalog_version FROM normalization_executions e
                WHERE (e.organization_id,e.data_source_id,e.id) = (i.organization_id,i.source_id,i.creation_execution_id) OFFSET 0
            ) e ON true
            ORDER BY page.position, i.side
            SQL, [$run->organization_id, $run->id, $run->applied_left, $through]);
        if ($rows === []) {
            return [];
        }

        $policy = ConfigurationVersion::query()->where('organization_id', $run->organization_id)
            ->where('configuration_id', $run->configuration_id)->findOrFail($run->configuration_version_id)->policy();
        $proposals = [];
        foreach (array_chunk($rows, 2) as $pair) {
            [$first, $second] = $pair + [null, null];
            if ($first === null || $second === null || $first->position !== $second->position
                || $first->side !== 'left' || $second->side !== 'right'
                || $first->source_id !== $run->left_source_id || $second->source_id !== $run->right_source_id
                || $first->outcome !== 'proposal' || $second->outcome !== 'proposal') {
                throw new LogicException('Apply requires a sealed reciprocal proposal.');
            }
            $left = MatchingRecord::fromRow($first, $this->currencies);
            $right = MatchingRecord::fromRow($second, $this->currencies);
            $proof = $this->evaluator->evaluate($policy, $left, CandidateProof::fromRow($first), $right, CandidateProof::fromRow($second));
            if ($proof['outcome'] !== FindingOutcome::Proposal || $left->reference === null) {
                throw new LogicException('Apply requires an exact financial proposal.');
            }
            $proposals[] = new StagedProposal($left->id, $right->id, $left->reference,
                (string) $left->amount->minorUnits(), $left->amount->currencyCode(), $left->amount->scale());
        }

        return $proposals;
    }
}
