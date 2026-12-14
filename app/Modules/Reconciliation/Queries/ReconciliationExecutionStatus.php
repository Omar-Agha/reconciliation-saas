<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Models\User;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Execution\ProcessingStage;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Models\RunExecution;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Reconciliation\Runs\RunStage;

final readonly class ReconciliationExecutionStatus
{
    public function __construct(private ReconciliationAccess $access) {}

    public function forRun(User $actor, int $runId): ExecutionStatus
    {
        $organization = $this->access->organizationForRead($actor);
        // Keep the stage and counters on the same committed statement snapshot as the execution state.
        $run = ReconciliationRun::query()->join('reconciliation_run_executions as e', fn ($join) => $join
            ->on('e.organization_id', 'reconciliation_runs.organization_id')->on('e.run_id', 'reconciliation_runs.id'))
            ->where('reconciliation_runs.organization_id', $organization)->where('reconciliation_runs.id', $runId)
            ->select(array_map(static fn (string $column): string => 'reconciliation_runs.'.$column, [
                'id', 'organization_id', 'configuration_id', 'configuration_version_id', 'purpose_code',
                'allocation_revision', 'left_source_id', 'left_role', 'left_cutoff', 'left_from', 'left_through', 'left_count', 'left_done',
                'right_source_id', 'right_role', 'right_cutoff', 'right_from', 'right_through', 'right_count', 'right_done',
                'currency_code', 'strategy_version', 'engine_version', 'projection_edition', 'limit_version',
                'initiated_by_user_id', 'initiated_membership_id', 'initiated_role', 'admitted_at', 'stage', 'failure_code',
                'matching_stage', 'searched_left', 'searched_right', 'evaluated_left', 'evaluated_right', 'financial_stage',
                'applied_left', 'accepted_count', 'withheld_count', 'reported_left', 'reported_right', 'completed_at',
            ]))
            ->selectRaw(<<<'SQL'
                json_build_object('state', e.state, 'actor_user_id', e.actor_user_id, 'membership_id', e.membership_id,
                    'failure', e.failure, 'revision', e.revision, 'no_progress_failures', e.no_progress_failures,
                    'worker_active', e.state = 'processing' AND e.lease_until > statement_timestamp(),
                    'available_at', CASE WHEN e.state = 'pending' AND e.available_at > statement_timestamp() THEN e.available_at END)
                  AS execution_status
                SQL)->firstOrFail();
        $status = (new RunExecution)->forceFill(json_decode((string) $run->getAttribute('execution_status'), true, flags: JSON_THROW_ON_ERROR));

        return new ExecutionStatus(RunDetails::fromRun($run), $status->state, ProcessingStage::forRun($run), (bool) $status->getAttribute('worker_active'), $status->revision,
            $status->actor_user_id, $status->membership_id, $status->failure, $status->no_progress_failures, $status->available_at,
            $status->state->canRetry() && $run->stage !== RunStage::Failed,
            $run->financial_stage === FinancialStage::AwaitingApply && $run->stage !== RunStage::Failed,
            $status->state === ExecutionState::Completed);
    }
}
