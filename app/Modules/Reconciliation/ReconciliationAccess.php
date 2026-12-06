<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** @internal Shared member authorization for Reconciliation. */
final readonly class ReconciliationAccess
{
    public function __construct(private TenantContext $tenant) {}

    public function organizationForRead(User $actor): int
    {
        $organizationId = $this->organizationForActor($actor);
        $this->authorize($actor->fresh(), $organizationId, OrganizationPermission::ViewFinancialRecords);

        return $organizationId;
    }

    /**
     * @template TResult
     *
     * @param  Closure(Organization, User, OrganizationMembership): TResult  $operation
     * @return TResult
     */
    public function mutate(
        User $actor,
        Closure $operation,
        OrganizationPermission $permission = OrganizationPermission::ManageReconciliationRules,
    ): mixed {
        $organizationId = $this->organizationForActor($actor);

        return DB::transaction(function () use ($actor, $organizationId, $operation, $permission): mixed {
            $organization = Organization::query()->sharedLock()->findOrFail($organizationId);
            $verifiedActor = User::query()->sharedLock()->find($actor->id);
            $membership = $this->authorize($verifiedActor, $organizationId, $permission);

            return $operation($organization, $verifiedActor, $membership);
        });
    }

    private function organizationForActor(User $actor): int
    {
        if ($this->tenant->membership()->user_id !== $actor->id) {
            throw new AuthorizationException;
        }

        return $this->tenant->organizationId();
    }

    /** @phpstan-assert User $actor */
    private function authorize(?User $actor, int $organizationId, OrganizationPermission $permission): OrganizationMembership
    {
        if ($actor === null || ! $actor->hasVerifiedEmail()) {
            throw new AuthorizationException;
        }

        $membership = OrganizationMembership::query()->where('organization_id', $organizationId)
            ->where('user_id', $actor->id)->first();
        if (! $membership?->role->allows($permission) || ! $membership->role->allows(OrganizationPermission::ViewFinancialRecords)) {
            throw new AuthorizationException;
        }

        return $membership;
    }
}
