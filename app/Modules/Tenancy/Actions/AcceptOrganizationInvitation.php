<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class AcceptOrganizationInvitation
{
    public function __construct(private FindOrganizationInvitation $find, private RecordAuditEvent $audit) {}

    public function execute(User $actor, string $token): OrganizationMembership
    {
        $organizationId = $this->find->execute($actor, $token)->organization_id;

        return DB::transaction(function () use ($actor, $organizationId, $token): OrganizationMembership {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organizationId);
            $verifiedActor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $invitation = $this->find->execute($verifiedActor, $token);

            if ($organization->memberships()->where('user_id', $verifiedActor->id)->exists()) {
                throw ValidationException::withMessages(['invitation' => __('You are already a member of this organization.')]);
            }

            $membership = $organization->memberships()->create(['user_id' => $verifiedActor->id, 'role' => $invitation->role]);
            $invitation->accepted_by_user_id = $verifiedActor->id;
            $invitation->accepted_at = now()->toImmutable();
            $invitation->save();

            $this->audit->execute(AuditAction::InvitationAccepted, $invitation, $verifiedActor, $organization, [
                'role' => $membership->role->value,
                'membership_id' => $membership->id,
            ]);

            return $membership;
        });
    }
}
