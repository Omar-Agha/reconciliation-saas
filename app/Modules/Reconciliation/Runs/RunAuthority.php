<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

use App\Models\User;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\ReconciliationAccess;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Transactions\Queries\PublishedInputs;
use App\Modules\Transactions\Queries\SourcePublicationGuard;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/** @internal Member-scoped admission and checkpoint authority. */
final readonly class RunAuthority
{
    public function __construct(private ReconciliationAccess $access, private SourcePublicationGuard $publication) {}

    /**
     * @template TResult
     *
     * @param  Closure(Organization, User, OrganizationMembership): TResult  $operation
     * @return TResult
     */
    public function mutate(User $actor, Closure $operation): mixed
    {
        return DB::transaction(function () use ($actor, $operation): mixed {
            DB::statement("SET LOCAL lock_timeout = '500ms'");
            DB::statement("SET LOCAL statement_timeout = '3s'");

            return $this->access->mutate($actor, $operation, OrganizationPermission::ExecuteReconciliation);
        });
    }

    /**
     * @template TResult
     *
     * @param  Closure(ReconciliationRun, User, Organization, OrganizationMembership): TResult  $operation
     * @return TResult
     */
    public function forRun(User $actor, int $runId, Closure $operation): mixed
    {
        return $this->mutate($actor, function (Organization $organization, User $member, OrganizationMembership $membership) use ($runId, $operation): mixed {
            return $operation($this->lockRun($membership, $runId), $member, $organization, $membership);
        });
    }

    /**
     * @template TResult
     *
     * @param  Closure(ReconciliationRun, User, Organization, OrganizationMembership, int): TResult  $operation
     * @return TResult
     */
    public function forApply(User $actor, int $runId, Closure $operation): mixed
    {
        return $this->mutate($actor, function (Organization $organization, User $member, OrganizationMembership $membership) use ($runId, $operation): mixed {
            $scope = ReconciliationRun::query()->where('organization_id', $organization->id)->findOrFail($runId);
            $this->assertInitiator($scope, $membership);
            $this->publication->lockPair($member, $scope->left_source_id, $scope->right_source_id);
            $purpose = DB::table('reconciliation_purposes')->where('organization_id', $organization->id)
                ->where('purpose_code', $scope->purpose_code->value);
            // Read the revision in a fresh statement after a potentially waiting lock.
            if ((clone $purpose)->lock('for no key update')->first(['purpose_code']) === null) {
                throw new LogicException('Missing scoped reconciliation purpose.');
            }
            $revision = $purpose->value('allocation_revision');
            $run = $this->lockRun($membership, $runId);

            return $operation($run, $member, $organization, $membership, $revision);
        });
    }

    private function lockRun(OrganizationMembership $membership, int $runId): ReconciliationRun
    {
        $run = ReconciliationRun::query()->where('organization_id', $membership->organization_id)
            ->lock('for no key update')->findOrFail($runId);

        $this->assertInitiator($run, $membership);

        if ($run->engine_version !== RunSemantics::ENGINE_VERSION || $run->limit_version !== RunSemantics::LIMIT_VERSION
            || $run->projection_edition !== PublishedInputs::PROJECTION_EDITION) {
            throw new LogicException('Unsupported reconciliation input contract.');
        }

        return $run;
    }

    private function assertInitiator(ReconciliationRun $run, OrganizationMembership $membership): void
    {
        if ($run->initiated_by_user_id !== $membership->user_id || $run->initiated_membership_id !== $membership->id) {
            throw new AuthorizationException;
        }
    }
}
