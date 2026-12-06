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
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/** @internal Member-scoped admission and checkpoint authority. */
final readonly class RunAuthority
{
    public function __construct(private ReconciliationAccess $access) {}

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
     * @param  Closure(ReconciliationRun, User): TResult  $operation
     * @return TResult
     */
    public function forInputLoading(User $actor, int $runId, Closure $operation): mixed
    {
        return $this->mutate($actor, function (Organization $organization, User $member, OrganizationMembership $membership) use ($runId, $operation): mixed {
            return $operation($this->lockForInputLoading($membership, $runId), $member);
        });
    }

    private function lockForInputLoading(OrganizationMembership $membership, int $runId): ReconciliationRun
    {
        $run = ReconciliationRun::query()->where('organization_id', $membership->organization_id)
            ->lock('for no key update')->findOrFail($runId);

        if ($run->initiated_by_user_id !== $membership->user_id || $run->initiated_membership_id !== $membership->id) {
            throw new AuthorizationException;
        }

        if ($run->engine_version !== RunSemantics::ENGINE_VERSION || $run->limit_version !== RunSemantics::LIMIT_VERSION
            || $run->projection_edition !== PublishedInputs::PROJECTION_EDITION) {
            throw new LogicException('Unsupported reconciliation input contract.');
        }

        return $run;
    }
}
