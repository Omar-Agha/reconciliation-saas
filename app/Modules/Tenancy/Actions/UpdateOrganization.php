<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;

final readonly class UpdateOrganization
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, string $name): Organization
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageOrganization, function (Organization $organization) use ($actor, $name): Organization {
            $organization->name = Organization::validatedName($name);

            if ($organization->isDirty('name')) {
                $organization->save();
                $this->audit->execute(AuditAction::OrganizationUpdated, $organization, $actor, $organization);
            }

            return $organization;
        });
    }
}
