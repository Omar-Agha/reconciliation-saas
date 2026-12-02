<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Tenancy\Models\OrganizationInvitation;
use App\Modules\Tenancy\Notifications\OrganizationInvitationNotice;
use App\Modules\Tenancy\OrganizationInvitationToken;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class SendOrganizationInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 30;

    public function __construct(public readonly int $organizationId, public readonly int $invitationId) {}

    /** @return list<WithoutOverlapping|EstablishTenantContext> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->invitationId))->releaseAfter(15)->expireAfter(180),
            new EstablishTenantContext($this->organizationId),
        ];
    }

    public function handle(TenantContext $context): void
    {
        $organization = $context->organization();
        $invitation = $organization->invitations()->findOrFail($this->invitationId);

        if (! $invitation->isPending() || $invitation->delivered_at !== null) {
            return;
        }

        $this->send($invitation, $organization->name);
        $invitation->delivered_at = now()->toImmutable();
        $invitation->save();
    }

    private function send(OrganizationInvitation $invitation, string $organizationName): void
    {
        $token = OrganizationInvitationToken::forNonce($invitation->token_nonce);

        if (! hash_equals($invitation->token_hash, OrganizationInvitationToken::digest($token))) {
            throw new RuntimeException('The invitation must be reissued after an application key change.');
        }

        $url = route('invitations.open').'#'.rawurlencode($token);

        try {
            Notification::route('mail', $invitation->email)->notify(new OrganizationInvitationNotice($organizationName, $url));
        } catch (TransportExceptionInterface) {
            throw new RuntimeException('Invitation delivery failed. Check the configured mail transport.');
        }
    }
}
