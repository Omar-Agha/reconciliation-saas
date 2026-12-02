<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class OrganizationAccess
{
    public function __construct(private TenantContext $context) {}

    /**
     * Acquire the organization lock before rechecking membership and changing any member or invitation.
     *
     * @template TResult
     *
     * @param  Closure(Organization, OrganizationMembership): TResult  $operation
     * @return TResult
     */
    public function mutate(User $actor, OrganizationPermission $permission, Closure $operation): mixed
    {
        $organizationId = $this->context->organizationId();

        if ($this->context->membership()->user_id !== $actor->id || ! $actor->hasVerifiedEmail()) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($organizationId, $actor, $permission, $operation): mixed {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organizationId);
            $membership = $organization->memberships()->where('user_id', $actor->id)->first();

            if ($membership === null || ! $membership->role->allows($permission)) {
                throw new AuthorizationException;
            }

            return $operation($organization, $membership);
        });
    }
}
