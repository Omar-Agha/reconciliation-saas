<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class InvestigationAccess
{
    public function __construct(private TenantContext $tenant) {}

    public function member(User $actor): OrganizationMembership
    {
        $scope = $this->tenant->membership();
        $member = OrganizationMembership::query()->where('organization_id', $scope->organization_id)
            ->where('user_id', $actor->id)->first();
        if ($scope->user_id !== $actor->id || $member?->id !== $scope->id || ! $actor->fresh()?->hasVerifiedEmail()
            || ! $member->role->allows(OrganizationPermission::ViewFinancialRecords)
            || ! $member->role->allows(OrganizationPermission::InvestigateExceptions)) {
            throw new AuthorizationException;
        }

        return $member;
    }
}
