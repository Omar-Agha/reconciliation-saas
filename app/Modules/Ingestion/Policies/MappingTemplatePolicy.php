<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Policies;

use App\Models\User;
use App\Modules\Ingestion\Models\MappingTemplate;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class MappingTemplatePolicy
{
    public function __construct(private TenantContext $context) {}

    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, OrganizationPermission::ViewFinancialRecords);
    }

    public function view(User $actor, MappingTemplate $template): bool
    {
        return $this->allows($actor, OrganizationPermission::ViewFinancialRecords, $template);
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, OrganizationPermission::ManageDataSources);
    }

    public function manage(User $actor, MappingTemplate $template): bool
    {
        return $this->allows($actor, OrganizationPermission::ManageDataSources, $template);
    }

    private function allows(User $actor, OrganizationPermission $permission, ?MappingTemplate $template = null): bool
    {
        try {
            $membership = $this->context->membership();
        } catch (AuthorizationException) {
            return false;
        }

        return $actor->hasVerifiedEmail() && $actor->id === $membership->user_id
            && $membership->role->allows($permission)
            && ($template === null || $template->organization_id === $membership->organization_id);
    }
}
