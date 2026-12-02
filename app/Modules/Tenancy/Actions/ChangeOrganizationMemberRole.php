<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class ChangeOrganizationMemberRole
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $membershipId, OrganizationRole $role): OrganizationMembership
    {
        return $this->access->mutate($actor, OrganizationPermission::ManageMembers, function (Organization $organization, OrganizationMembership $actingMembership) use ($actor, $membershipId, $role): OrganizationMembership {
            $membership = $organization->memberships()->findOrFail($membershipId);
            $previous = $membership->role;

            if (! $actingMembership->role->canAssign($role) || $previous === OrganizationRole::Owner) {
                throw new AuthorizationException(__('This role change requires the ownership transfer workflow.'));
            }

            if ($previous !== $role) {
                $membership->role = $role;
                $membership->save();
                $this->audit->execute(AuditAction::MemberRoleChanged, $membership, $actor, $organization, [
                    'member_user_id' => $membership->user_id,
                    'previous_role' => $previous->value,
                    'role' => $role->value,
                ]);
            }

            return $membership;
        });
    }
}
