<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Execution\RetryIntent;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Models\RunExecution;
use App\Modules\Reconciliation\Runs\RunAuthority;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use OverflowException;

final readonly class RetryReconciliation
{
    public function __construct(private RunAuthority $authority, private RecordAuditEvent $audit) {}

    /** Return the new execution revision. The scheduler discovers the pending run after commit. */
    public function execute(User $actor, int $runId, RetryIntent $intent): int
    {
        return $this->authority->mutate($actor, function (
            Organization $organization, User $member, OrganizationMembership $membership,
        ) use ($runId, $intent): int {
            $run = ReconciliationRun::query()->where('organization_id', $organization->id)->lock('for no key update')->findOrFail($runId);
            $scope = RunExecution::forRun($organization->id, $runId);
            $execution = (clone $scope)->lock('for no key update')->firstOrFail();
            $sameExecutor = $execution->actor_user_id === $member->id && $execution->membership_id === $membership->id;
            if ($intent === RetryIntent::Retry ? ! $sameExecutor
                : $sameExecutor || ! in_array($membership->role, [OrganizationRole::Owner, OrganizationRole::Admin], true)) {
                throw new AuthorizationException;
            }
            if (! $execution->state->canRetry() || $run->stage === RunStage::Failed) {
                throw new LogicException('Reconciliation execution is not eligible for continuation.');
            }
            if ($execution->revision === PHP_INT_MAX) {
                throw new OverflowException('Reconciliation execution revision exhausted.');
            }

            $revision = $execution->revision + 1;
            $scope->update([
                'revision' => $revision, 'state' => ExecutionState::Pending->value, 'actor_user_id' => $member->id,
                'membership_id' => $membership->id, 'failure' => null, 'no_progress_failures' => 0,
                'available_at' => DB::raw('clock_timestamp()'), 'due_at' => DB::raw('clock_timestamp()'),
            ]);
            $this->audit->execute($intent === RetryIntent::Adopt ? AuditAction::ReconciliationRunAdopted : AuditAction::ReconciliationRunRetried,
                $run, $member, $organization, [
                    'purpose_code' => $run->purpose_code->value, 'previous_actor_id' => $execution->actor_user_id,
                    'previous_membership_id' => $execution->membership_id, 'actor_id' => $member->id, 'membership_id' => $membership->id,
                    'role' => $membership->role->value, 'revision' => $revision, 'previous_failure' => $execution->failure?->value,
                ]);

            return $revision;
        });
    }
}
