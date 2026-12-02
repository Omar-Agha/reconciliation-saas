<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Validation\ValidationException;

final readonly class RevokeOrganizationInvitation
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $invitationId): void
    {
        $this->access->mutate($actor, OrganizationPermission::ManageMembers, function (Organization $organization) use ($actor, $invitationId): void {
            $invitation = $organization->invitations()->findOrFail($invitationId);

            if (! $invitation->isPending()) {
                throw ValidationException::withMessages(['invitation' => __('Only pending invitations can be revoked.')]);
            }

            $invitation->revoked_at = now()->toImmutable();
            $invitation->save();
            $this->audit->execute(AuditAction::InvitationRevoked, $invitation, $actor, $organization);
        });
    }
}
