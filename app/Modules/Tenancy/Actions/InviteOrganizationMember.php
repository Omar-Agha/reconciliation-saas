<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Jobs\SendOrganizationInvitation;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationInvitation;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\OrganizationAccess;
use App\Modules\Tenancy\OrganizationInvitationToken;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class InviteOrganizationMember
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, string $email, OrganizationRole $role): OrganizationInvitation
    {
        $invitation = $this->access->mutate($actor, OrganizationPermission::ManageMembers, function (Organization $organization, OrganizationMembership $actingMembership) use ($actor, $email, $role): OrganizationInvitation {
            if (! $actingMembership->role->canAssign($role)) {
                throw new AuthorizationException(__('The requested role cannot be assigned by invitation.'));
            }

            $email = User::normalizeEmail($email);
            Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:255']])->validate();

            if ($organization->memberships()->whereHas('user', fn ($query) => $query->where('email', $email))->exists()) {
                throw ValidationException::withMessages(['email' => __('This address already belongs to an organization member.')]);
            }

            $openInvitation = $organization->invitations()
                ->where('email', $email)
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                ->first();

            if ($openInvitation?->isPending()) {
                if ($openInvitation->role !== $role) {
                    throw ValidationException::withMessages(['email' => __('Revoke the existing invitation to assign a different role.')]);
                }

                return $openInvitation;
            }

            if ($openInvitation !== null) {
                $openInvitation->revoked_at = now()->toImmutable();
                $openInvitation->save();
                $this->audit->execute(AuditAction::InvitationRevoked, $openInvitation, $actor, $organization, ['reason' => 'expired']);
            }

            $nonce = (string) Str::uuid();
            $invitation = $organization->invitations()->create([
                'email' => $email,
                'role' => $role,
                'token_nonce' => $nonce,
                'token_hash' => OrganizationInvitationToken::digest(OrganizationInvitationToken::forNonce($nonce)),
                'expires_at' => now()->addDays(7),
                'invited_by_user_id' => $actor->id,
            ]);

            $this->audit->execute(AuditAction::InvitationCreated, $invitation, $actor, $organization, ['role' => $role->value]);

            return $invitation;
        });

        if ($invitation->delivered_at === null) {
            SendOrganizationInvitation::dispatch($invitation->organization_id, $invitation->id)->afterCommit();
        }

        return $invitation;
    }
}
