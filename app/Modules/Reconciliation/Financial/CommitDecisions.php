<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Financial;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Reconciliation\Models\ReconciliationMatch;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Transactions\Queries\PublishedInputBoundary;
use Illuminate\Support\Facades\DB;
use LogicException;
use OverflowException;

/** Bounded persistence within Apply's source, purpose and run locks. */
final readonly class CommitDecisions
{
    public function __construct(private RecordAuditEvent $audit) {}

    /**
     * @param  list<ApplyDecision>  $decisions
     * @return array<int,int> left canonical ID to accepted match ID
     */
    public function write(
        ReconciliationRun $run,
        User $actor,
        Organization $organization,
        OrganizationMembership $membership,
        int $revision,
        PublishedInputBoundary $boundary,
        array $decisions,
    ): array {
        $matches = $this->accept($run, $actor, $organization, $membership, $revision, $boundary, $decisions);
        $updates = [];
        foreach ($decisions as $decision) {
            $left = $decision->proposal->left;
            $updates[] = [
                'left_id' => $left, 'disposition' => $decision->disposition->value,
                'match_id' => $matches[$left] ?? null, 'evidence' => $decision->evidence(),
            ];
        }
        if ($updates !== []) {
            DB::update(<<<'SQL'
                UPDATE reconciliation_run_findings f
                SET apply_disposition = decisions.disposition, applied_match_id = decisions.match_id,
                    apply_evidence = decisions.evidence, applied_at = clock_timestamp(), applied_role = ?,
                    apply_checked_revision = ?, apply_left_cutoff = ?, apply_right_cutoff = ?
                FROM jsonb_to_recordset(?::jsonb) AS decisions(left_id bigint, disposition text, match_id bigint, evidence jsonb)
                WHERE (f.organization_id,f.run_id,f.transaction_id) = (?,?,decisions.left_id)
                SQL, [$membership->role->value, $revision, $boundary->sourceSequences[$run->left_source_id],
                $boundary->sourceSequences[$run->right_source_id], json_encode($updates, JSON_THROW_ON_ERROR),
                $run->organization_id, $run->id]);
        }

        return $matches;
    }

    /**
     * @param  list<ApplyDecision>  $decisions
     * @return array<int,int>
     */
    private function accept(
        ReconciliationRun $run,
        User $actor,
        Organization $organization,
        OrganizationMembership $membership,
        int $revision,
        PublishedInputBoundary $boundary,
        array $decisions,
    ): array {
        $accepted = [];
        foreach ($decisions as $decision) {
            if ($decision->disposition !== ApplyDisposition::Accepted) {
                continue;
            }
            $proposal = $decision->proposal;
            $accepted[] = [
                'left_id' => $proposal->left, 'right_id' => $proposal->right, 'minor' => $proposal->minor,
                'currency' => $proposal->currency, 'scale' => $proposal->scale,
                'left_witness' => $decision->left->referenceObservationId,
                'right_witness' => $decision->right->referenceObservationId, 'offset' => count($accepted) + 1,
            ];
        }
        if ($accepted === []) {
            return [];
        }
        if (count($accepted) > PHP_INT_MAX - $revision) {
            throw new OverflowException('Reconciliation purpose revision exhausted.');
        }

        $rows = DB::selectFromWriteConnection(<<<'SQL'
            INSERT INTO reconciliation_matches (organization_id,purpose_code,run_id,configuration_version_id,
                actor_user_id,membership_id,actor_role,strategy_version,engine_version,left_checked_cutoff,right_checked_cutoff,
                checked_revision,opened_revision,left_transaction_id,right_transaction_id,currency_code,currency_scale,
                left_minor,right_minor,left_checked_reference_id,right_checked_reference_id)
            SELECT ?,?,?,?,?,?,?,?,?,?,?,?::bigint,?::bigint + a."offset",
                a.left_id,a.right_id,a.currency,a.scale,a.minor,a.minor,a.left_witness,a.right_witness
            FROM jsonb_to_recordset(?::jsonb) AS a(left_id bigint,right_id bigint,minor bigint,currency text,scale smallint,
                left_witness bigint,right_witness bigint,"offset" int)
            ORDER BY a."offset"
            RETURNING id,left_transaction_id,right_transaction_id,opened_revision
            SQL, [$run->organization_id, $run->purpose_code->value, $run->id, $run->configuration_version_id, $actor->id,
            $membership->id, $membership->role->value, $run->strategy_version, $run->engine_version,
            $boundary->sourceSequences[$run->left_source_id], $boundary->sourceSequences[$run->right_source_id],
            $revision, $revision, json_encode($accepted, JSON_THROW_ON_ERROR)]);

        $matches = array_column($rows, 'id', 'left_transaction_id');
        DB::insert(<<<'SQL'
            INSERT INTO reconciliation_match_participants (organization_id,match_id,run_id,purpose_code,side,source_id,transaction_id,
                primary_minor,allocated_minor,currency_code,currency_scale,opened_revision)
            SELECT m.organization_id,m.id,m.run_id,m.purpose_code,p.side,p.source,p.transaction,p.minor,p.minor,
                m.currency_code,m.currency_scale,m.opened_revision
            FROM jsonb_array_elements_text(?::jsonb) written(id)
            JOIN reconciliation_matches m ON (m.organization_id,m.run_id,m.id) = (?,?,written.id::bigint)
            CROSS JOIN LATERAL (VALUES ('left',?::bigint,m.left_transaction_id,m.left_minor),
                                       ('right',?::bigint,m.right_transaction_id,m.right_minor)) p(side,source,transaction,minor)
            SQL, [json_encode(array_values($matches), JSON_THROW_ON_ERROR), $run->organization_id, $run->id,
            $run->left_source_id, $run->right_source_id]);

        $advanced = DB::table('reconciliation_purposes')->where('organization_id', $run->organization_id)
            ->where('purpose_code', $run->purpose_code->value)->where('allocation_revision', $revision)
            ->update(['allocation_revision' => $revision + count($matches)]);
        if ($advanced !== 1) {
            throw new LogicException('Reconciliation purpose revision changed under Apply.');
        }

        $this->audit->executeBatch(AuditAction::ReconciliationMatchAccepted, $actor, $organization, array_map(
            static fn ($row): array => [
                'target' => (new ReconciliationMatch)->forceFill(['id' => $row->id]),
                'metadata' => [
                    'run_id' => $run->id, 'purpose_code' => $run->purpose_code->value,
                    'left_transaction_id' => $row->left_transaction_id, 'right_transaction_id' => $row->right_transaction_id,
                    'allocation_revision' => $row->opened_revision, 'configuration_version_id' => $run->configuration_version_id,
                    'strategy_version' => $run->strategy_version, 'engine_version' => $run->engine_version,
                    'outcome' => ApplyDisposition::Accepted->value, 'membership_id' => $membership->id, 'role' => $membership->role->value,
                ],
            ], $rows,
        ));

        return $matches;
    }
}
