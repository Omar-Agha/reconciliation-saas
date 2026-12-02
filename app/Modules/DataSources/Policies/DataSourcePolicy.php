<?php

declare(strict_types=1);

namespace App\Modules\DataSources\Policies;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class DataSourcePolicy
{
    public function __construct(private TenantContext $context) {}

    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, OrganizationPermission::ViewFinancialRecords);
    }

    public function view(User $actor, DataSource $source): bool
    {
        return $this->allows($actor, OrganizationPermission::ViewFinancialRecords, $source);
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, OrganizationPermission::ManageDataSources);
    }

    public function update(User $actor, DataSource $source): bool
    {
        return $source->isActive() && $this->allows($actor, OrganizationPermission::ManageDataSources, $source);
    }

    public function archive(User $actor, DataSource $source): bool
    {
        return $this->allows($actor, OrganizationPermission::ManageDataSources, $source);
    }

    public function restore(User $actor, DataSource $source): bool
    {
        return $this->allows($actor, OrganizationPermission::ManageDataSources, $source);
    }

    public function delete(User $actor, DataSource $source): bool
    {
        return false;
    }

    private function allows(User $actor, OrganizationPermission $permission, ?DataSource $source = null): bool
    {
        try {
            $membership = $this->context->membership();
        } catch (AuthorizationException) {
            return false;
        }

        return $actor->hasVerifiedEmail()
            && $membership->user_id === $actor->id
            && ($source === null || $membership->organization_id === $source->organization_id)
            && $membership->role->allows($permission);
    }
}
