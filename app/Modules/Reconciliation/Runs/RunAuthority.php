<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

use App\Models\User;
use App\Modules\Reconciliation\Execution\ExecutionClaimLost;
use App\Modules\Reconciliation\Execution\ExecutionPage;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Execution\ExecutionTransaction;
use App\Modules\Reconciliation\Execution\ExecutionVersions;
use App\Modules\Reconciliation\Execution\ProcessingStage;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Models\RunExecution;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Transactions\Queries\SourcePublicationGuard;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/** @internal Member-scoped admission and checkpoint authority. */
final readonly class RunAuthority
{
    public function __construct(
        private ReconciliationAccess $access,
        private SourcePublicationGuard $publication,
        private ExecutionTransaction $transactions,
    ) {}

    /**
     * @template TResult
     *
     * @param  Closure(Organization, User, OrganizationMembership): TResult  $operation
     * @return TResult
     */
    public function mutate(User $actor, Closure $operation, bool $workerPage = false): mixed
    {
        return $this->transactions->run(
            fn (): mixed => $this->access->mutate($actor, $operation, OrganizationPermission::ExecuteReconciliation),
            $workerPage,
        );
    }

    /**
     * @template TResult
     *
     * @param  Closure(ReconciliationRun, User, Organization, OrganizationMembership): TResult  $operation
     * @return TResult
     */
    public function forRun(User $actor, int $runId, Closure $operation, ?ExecutionPage $page = null, bool $cancelling = false): mixed
    {
        return $this->mutate($actor, function (Organization $organization, User $member, OrganizationMembership $membership) use ($runId, $operation, $page, $cancelling): mixed {
            return $operation($this->lockRun($membership, $runId, $page, $cancelling), $member, $organization, $membership);
        }, $page !== null);
    }

    /**
     * @template TResult
     *
     * @param  Closure(ReconciliationRun, User, Organization, OrganizationMembership, int): TResult  $operation
     * @return TResult
     */
    public function forApply(User $actor, int $runId, Closure $operation, ?ExecutionPage $page = null): mixed
    {
        return $this->mutate($actor, function (Organization $organization, User $member, OrganizationMembership $membership) use ($runId, $operation, $page): mixed {
            $scope = ReconciliationRun::query()->where('organization_id', $organization->id)->findOrFail($runId);
            $this->assertExecutor(RunExecution::forRun($organization->id, $runId)->firstOrFail(), $membership);
            $this->publication->lockPair($member, $scope->left_source_id, $scope->right_source_id);
            $purpose = DB::table('reconciliation_purposes')->where('organization_id', $organization->id)
                ->where('purpose_code', $scope->purpose_code->value);
            // Read the revision in a fresh statement after a potentially waiting lock.
            if ((clone $purpose)->lock('for no key update')->first(['purpose_code']) === null) {
                throw new LogicException('Missing scoped reconciliation purpose.');
            }
            $revision = $purpose->value('allocation_revision');
            $run = $this->lockRun($membership, $runId, $page);

            return $operation($run, $member, $organization, $membership, $revision);
        }, $page !== null);
    }

    private function lockRun(OrganizationMembership $membership, int $runId, ?ExecutionPage $page, bool $cancelling = false): ReconciliationRun
    {
        $run = ReconciliationRun::query()->where('organization_id', $membership->organization_id)
            ->lock('for no key update')->findOrFail($runId);
        $execution = RunExecution::forRun($membership->organization_id, $runId)->lock('for no key update')->firstOrFail();
        $this->assertExecutor($execution, $membership);

        if (! $cancelling && ! ExecutionVersions::supportsPins($run)) {
            throw new LogicException('Unsupported reconciliation input contract.');
        }
        if ($cancelling) {
            return $run;
        }
        if ($page === null) {
            if ($execution->state === ExecutionState::Processing
                || ($execution->state === ExecutionState::Pending && ($execution->revision !== 1 || $execution->deliveries !== 0))) {
                throw new ExecutionClaimLost;
            }

            return $run;
        }

        $claim = $page->claim;
        if ($claim->organizationId !== $run->organization_id || $claim->runId !== $runId
            || $execution->progress !== $page->progress || ProcessingStage::forRun($run) !== $page->stage) {
            throw new ExecutionClaimLost;
        }
        $authorized = DB::selectOne(<<<'SQL'
            SELECT set_config('reconciliation.claim_token', claim_token::text, true),
                   set_config('reconciliation.revision', revision::text, true)
            FROM reconciliation_run_executions
            WHERE (organization_id,run_id,revision,claim_token) = (?,?,?,?::uuid)
              AND state = 'processing' AND lease_until > clock_timestamp()
            SQL, [$claim->organizationId, $runId, $claim->revision, $claim->token]);
        if ($authorized === null) {
            throw new ExecutionClaimLost;
        }

        return $run;
    }

    private function assertExecutor(RunExecution $execution, OrganizationMembership $membership): void
    {
        if ($execution->actor_user_id !== $membership->user_id || $execution->membership_id !== $membership->id) {
            throw new AuthorizationException;
        }
    }
}
