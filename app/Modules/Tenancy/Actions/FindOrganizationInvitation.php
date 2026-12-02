<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Tenancy\Models\OrganizationInvitation;
use App\Modules\Tenancy\OrganizationInvitationToken;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class FindOrganizationInvitation
{
    public function execute(User $actor, string $token): OrganizationInvitation
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            throw (new ModelNotFoundException)->setModel(OrganizationInvitation::class);
        }

        $invitation = OrganizationInvitation::query()
            ->where('token_hash', OrganizationInvitationToken::digest($token))
            ->with('organization')
            ->firstOrFail();

        if (! $actor->hasVerifiedEmail() || User::normalizeEmail($actor->email) !== $invitation->email) {
            throw new AuthorizationException(__('This invitation requires the verified email address of the invited account.'));
        }

        if (! $invitation->isPending()) {
            throw (new ModelNotFoundException)->setModel(OrganizationInvitation::class);
        }

        return $invitation;
    }
}
