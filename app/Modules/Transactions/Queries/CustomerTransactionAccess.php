<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class CustomerTransactionAccess
{
    public function __construct(private TenantContext $tenant) {}

    public function member(User $actor, OrganizationPermission $permission = OrganizationPermission::ViewFinancialRecords): OrganizationMembership
    {
        $member = OrganizationMembership::query()->where('organization_id', $this->tenant->organizationId())
            ->where('user_id', $actor->id)->first();
        if ($this->tenant->membership()->user_id !== $actor->id || ! $actor->fresh()?->hasVerifiedEmail()
            || ! $member?->role->allows($permission)) {
            throw new AuthorizationException;
        }

        return $member;
    }

    public static function administersIdentity(OrganizationRole $role): bool
    {
        return in_array($role, [OrganizationRole::Owner, OrganizationRole::Admin], true)
            && $role->allows(OrganizationPermission::ManageDataSources);
    }
}
