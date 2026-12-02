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
use Illuminate\Validation\ValidationException;

final readonly class TransferOrganizationOwnership
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $membershipId): void
    {
        $this->access->mutate($actor, OrganizationPermission::TransferOwnership, function (Organization $organization, OrganizationMembership $owner) use ($actor, $membershipId): void {
            $successor = $organization->memberships()->findOrFail($membershipId);

            if ($successor->is($owner)) {
                throw ValidationException::withMessages(['membership' => __('Select another member to receive ownership.')]);
            }

            $successorUser = User::query()->lockForUpdate()->findOrFail($successor->user_id);

            if (! $successorUser->hasVerifiedEmail()) {
                throw ValidationException::withMessages(['membership' => __('The new owner must have a verified email address.')]);
            }

            $owner->role = OrganizationRole::Admin;
            $owner->save();
            $successor->role = OrganizationRole::Owner;
            $successor->save();

            $this->audit->execute(AuditAction::OwnershipTransferred, $organization, $actor, $organization, [
                'previous_owner_user_id' => $owner->user_id,
                'owner_user_id' => $successor->user_id,
            ]);
        });
    }
}
