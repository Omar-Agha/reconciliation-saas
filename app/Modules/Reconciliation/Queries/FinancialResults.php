<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Models\User;
use App\Modules\Reconciliation\Financial\ApplyDisposition;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Matching\FindingOutcome;
use App\Modules\Reconciliation\Models\ReconciliationMatch;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Transactions\Queries\CurrentMatchEvidence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class FinancialResults
{
    public function __construct(private ReconciliationAccess $access, private CurrentMatchEvidence $evidence, private CustomerReconciliation $customer) {}

    public function report(User $actor, int $runId): ?ReconciliationReport
    {
        $run = $this->run($actor, $runId);
        if ($run->financial_stage !== FinancialStage::Completed) {
            return null;
        }
        // Group the immutable per-unit summary, never rescan the run's source or findings.
        $totals = DB::scalar(<<<'SQL'
            SELECT coalesce(jsonb_agg(to_jsonb(totals) ORDER BY side,currency,scale),'[]'::jsonb)::text
            FROM (
                SELECT split_part(key,':',1) AS side, split_part(key,':',2) AS currency,
                    split_part(key,':',3)::integer AS scale,
                    sum((value->>'records')::integer) AS admitted,
                    coalesce(sum((value->>'records')::integer) FILTER (WHERE split_part(key,':',4) = 'accepted'),0) AS accepted,
                    coalesce(sum((value->>'records')::integer) FILTER (WHERE split_part(key,':',4) = 'already_reconciled'),0) AS previously_reconciled,
                    coalesce(sum((value->>'records')::integer)
                        FILTER (WHERE split_part(key,':',4) NOT IN ('accepted','already_reconciled')),0) AS unresolved,
                    sum((value->>'primary_minor')::numeric)::text AS primary_minor,
                    coalesce(sum((value->>'primary_minor')::numeric)
                        FILTER (WHERE split_part(key,':',4) = 'accepted'),0)::text AS accepted_minor,
                    coalesce(sum((value->>'primary_minor')::numeric)
                        FILTER (WHERE split_part(key,':',4) = 'already_reconciled'),0)::text AS previously_reconciled_minor,
                    coalesce(sum((value->>'primary_minor')::numeric)
                        FILTER (WHERE split_part(key,':',4) NOT IN ('accepted','already_reconciled')),0)::text AS unresolved_minor,
                    sum((value->>'discrepancies')::integer) AS discrepancies,
                    sum((value->>'signed_delta_minor')::numeric)::text AS signed_delta_minor,
                    sum((value->>'absolute_delta_minor')::numeric)::text AS absolute_delta_minor
                FROM jsonb_each(?::jsonb)
                GROUP BY 1,2,3
            ) totals
            SQL, [json_encode($run->report_buckets, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)]);

        return new ReconciliationReport(RunDetails::fromRun($run), $run->report_buckets,
            json_decode($totals, true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return list<FinancialOutcome> */
    public function outcomes(User $actor, int $runId, RunSide $side, int $after = 0, int $limit = 32): array
    {
        $run = $this->run($actor, $runId);
        $this->validatePage($after, $limit);
        if ($run->matching_stage !== MatchingStage::Evaluated) {
            return [];
        }

        $rows = DB::select(<<<'SQL'
            WITH page AS MATERIALIZED (
                SELECT f.organization_id,f.run_id,f.transaction_id,f.position,f.outcome,f.delta_minor,
                    CASE WHEN f.outcome = 'proposal' THEN
                        CASE WHEN f.side = 'left' THEN f.transaction_id ELSE f.sole_transaction_id END END AS anchor
                FROM reconciliation_run_findings f
                WHERE (f.organization_id,f.run_id,f.side) = (?,?,?) AND f.position > ?
                ORDER BY f.position LIMIT ?
            )
            SELECT page.*, d.apply_disposition,d.applied_match_id,d.apply_evidence,d.apply_checked_revision,
                d.apply_left_cutoff,d.apply_right_cutoff
            FROM page LEFT JOIN LATERAL (
                SELECT f.apply_disposition,f.applied_match_id,f.apply_evidence,f.apply_checked_revision,f.apply_left_cutoff,f.apply_right_cutoff
                FROM reconciliation_run_findings f
                WHERE (f.organization_id,f.run_id,f.transaction_id) = (page.organization_id,page.run_id,page.anchor)
                OFFSET 0
            ) d ON true ORDER BY page.position
            SQL, [$run->organization_id, $runId, $side->value, $after, $limit]);

        return array_map(static fn ($row): FinancialOutcome => new FinancialOutcome(
            $row->transaction_id, $row->position, FindingOutcome::from($row->outcome),
            $row->apply_disposition === null ? null : ApplyDisposition::from($row->apply_disposition),
            $row->applied_match_id, $row->apply_evidence === null ? null : json_decode($row->apply_evidence, true, flags: JSON_THROW_ON_ERROR),
            $row->delta_minor === null ? null : (string) $row->delta_minor, $row->apply_checked_revision,
            $row->apply_left_cutoff, $row->apply_right_cutoff,
        ), $rows);
    }

    /** @return list<ReconciliationDecision> */
    public function decisions(User $actor, int $runId, int $after = 0, int $limit = 32, bool $current = false): array
    {
        $run = $this->run($actor, $runId);
        $this->validatePage($after, $limit);
        $rows = DB::select(<<<'SQL'
            WITH page AS MATERIALIZED (
                SELECT m.* FROM reconciliation_matches m WHERE (m.organization_id,m.run_id) = (?,?) AND m.id > ?
                ORDER BY m.id LIMIT ?
            )
            SELECT page.*, l.reference_value, l.reference_observation_id AS left_captured_reference_id,
                r.reference_observation_id AS right_captured_reference_id
            FROM page
            JOIN LATERAL (SELECT i.reference_observation_id,i.reference_value FROM reconciliation_run_records i
                WHERE (i.organization_id,i.run_id,i.transaction_id) = (page.organization_id,page.run_id,page.left_transaction_id) OFFSET 0) l ON true
            JOIN LATERAL (SELECT i.reference_observation_id FROM reconciliation_run_records i
                WHERE (i.organization_id,i.run_id,i.transaction_id) = (page.organization_id,page.run_id,page.right_transaction_id) OFFSET 0) r ON true
            ORDER BY page.id
            SQL, [$run->organization_id, $run->id, $after, $limit]);

        $live = ['participants' => [], 'boundary' => null];
        if ($current && $rows !== []) {
            $participants = [];
            foreach ($rows as $row) {
                $participants[] = ['source' => $run->left_source_id, 'transaction' => $row->left_transaction_id, 'reference' => $row->reference_value];
                $participants[] = ['source' => $run->right_source_id, 'transaction' => $row->right_transaction_id, 'reference' => $row->reference_value];
            }
            $live = $this->evidence->check($actor, $run->left_source_id, $run->right_source_id, $participants);
        }

        return array_map(static fn ($row): ReconciliationDecision => new ReconciliationDecision(
            $row->id, $run->id, $row->left_transaction_id, $row->right_transaction_id, (string) $row->left_minor,
            $row->currency_code, $row->currency_scale, $row->opened_revision, $row->configuration_version_id, $row->actor_user_id,
            $row->decided_at, $row->left_checked_cutoff, $row->right_checked_cutoff,
            $row->left_captured_reference_id, $row->right_captured_reference_id, $row->left_checked_reference_id, $row->right_checked_reference_id,
            $live['participants'][$row->left_transaction_id] ?? null, $live['participants'][$row->right_transaction_id] ?? null,
            $live['boundary']->sourceSequences[$run->left_source_id] ?? null, $live['boundary']->sourceSequences[$run->right_source_id] ?? null, (string) $row->delta_minor,
        ), $rows);
    }

    /** @param list<int> $ids @return array<int,string> */
    public function listEvidence(User $actor, array $ids): array
    {
        if (count($ids) > 50) {
            throw new InvalidArgumentException('Invalid match list page.');
        }

        $rows = $this->customer->matches($actor)->whereIntegerInRaw('reconciliation_matches.id', $ids)->get();
        $result = [];
        foreach ($rows->chunk(32) as $page) {
            $participants = [];
            $pairs = [];
            foreach ($page as $match) {
                /** @var ReconciliationMatch $match */
                $reference = $match->getAttribute('reference_value');
                if (! is_string($reference)) {
                    $result[(int) $match->getKey()] = 'unavailable';

                    continue;
                }
                $pairs[(int) $match->getKey()] = count($participants);
                foreach (['left', 'right'] as $side) {
                    $participants[] = ['source' => (int) $match->getAttribute($side.'_source_id'),
                        'transaction' => (int) $match->getAttribute($side.'_transaction_id'), 'reference' => $reference];
                }
            }

            $current = $this->evidence->checkPage($actor, $participants);
            foreach ($pairs as $id => $left) {
                $result[$id] = ReconciliationDecision::evidenceStatus($current[$left] ?? null, $current[$left + 1] ?? null);
            }
        }

        return $result;
    }

    private function run(User $actor, int $runId): ReconciliationRun
    {
        return ReconciliationRun::query()->where('organization_id', $this->access->organizationForRead($actor))->findOrFail($runId);
    }

    private function validatePage(int $after, int $limit): void
    {
        if ($after < 0 || $limit < 1 || $limit > 32) {
            throw new InvalidArgumentException('Invalid financial result page.');
        }
    }
}
