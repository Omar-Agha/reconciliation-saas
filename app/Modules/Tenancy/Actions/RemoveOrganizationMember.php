<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class RemoveOrganizationMember
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $membershipId): void
    {
        $this->access->mutate($actor, OrganizationPermission::ManageMembers, function (Organization $organization) use ($actor, $membershipId): void {
            $membership = $organization->memberships()->findOrFail($membershipId);

            if ($membership->role === OrganizationRole::Owner) {
                throw new AuthorizationException(__('Transfer ownership before removing the current owner.'));
            }

            $this->audit->execute(AuditAction::MemberRemoved, $membership, $actor, $organization, [
                'member_user_id' => $membership->user_id,
                'role' => $membership->role->value,
            ]);
            $membership->delete();
        });
    }
}
