<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Tenancy\Actions\AcceptOrganizationInvitation;
use App\Modules\Tenancy\Actions\InviteOrganizationMember;
use App\Modules\Tenancy\Actions\RevokeOrganizationInvitation;
use App\Modules\Tenancy\Enums\OrganizationRole as Role;
use App\Modules\Tenancy\Jobs\EstablishTenantContext;
use App\Modules\Tenancy\Jobs\SendOrganizationInvitation;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationInvitation;
use App\Modules\Tenancy\Notifications\OrganizationInvitationNotice;
use App\Modules\Tenancy\OrganizationInvitationToken;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

function sendTestInvitation(User $actor, Organization $org, string $email, Role $role = Role::Analyst): OrganizationInvitation
{
    return app(TenantContext::class)->runForMember($actor, $org->id, fn () => app(InviteOrganizationMember::class)->execute($actor, $email, $role));
}

it('audits a seven-day invitation and queues delivery with opaque identifiers only', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $email = 'invitee@example.test';

    $invitation = sendTestInvitation($owner, $org, strtoupper($email));
    $repeated = sendTestInvitation($owner, $org, $email);
    $token = OrganizationInvitationToken::forNonce($invitation->token_nonce);

    expect($invitation->email)->toBe($email)
        ->and($repeated->id)->toBe($invitation->id)
        ->and($invitation->expires_at->isBetween(now()->addDays(7)->subSeconds(3), now()->addDays(7)->addSecond()))->toBeTrue()
        ->and($invitation->token_hash)->not->toBe($token);
    Queue::assertPushed(SendOrganizationInvitation::class, function (SendOrganizationInvitation $job) use ($org, $invitation, $email, $token): bool {
        return $job->organizationId === $org->id && $job->invitationId === $invitation->id
            && ! str_contains(serialize($job), $email) && ! str_contains(serialize($job), $token);
    });
    $audit = AuditEvent::query()->where('action', AuditAction::InvitationCreated->value)->sole();
    expect($audit->metadata)->toBe(['role' => Role::Analyst->value]);
    expect($audit->toJson())->not->toContain($email, $token, $invitation->token_hash);
});

it('requires the invited verified identity and accepts an invitation exactly once', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $invitee = User::factory()->unverified()->create();
    $wrongUser = User::factory()->create();
    $invitation = sendTestInvitation($owner, $org, $invitee->email);
    $token = OrganizationInvitationToken::forNonce($invitation->token_nonce);
    $accept = app(AcceptOrganizationInvitation::class);

    expect(fn () => $accept->execute($wrongUser, $token))->toThrow(AuthorizationException::class);
    expect(fn () => $accept->execute($invitee, $token))->toThrow(AuthorizationException::class);
    $invitee->markEmailAsVerified();

    $this->actingAs($invitee)->post('/invitations/capture', ['token' => $token])->assertRedirect();
    $this->get('/invitations/accept')->assertOk();
    $this->post('/invitations/accept', ['invitation_id' => $invitation->id + 1])->assertConflict();
    $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $org->id, 'user_id' => $invitee->id]);
    $this->post('/invitations/accept', ['invitation_id' => $invitation->id])->assertRedirect();

    expect(fn () => $accept->execute($invitee, $token))->toThrow(ModelNotFoundException::class);
    $this->assertDatabaseHas('organization_memberships', ['organization_id' => $org->id, 'user_id' => $invitee->id, 'role' => 'analyst']);
    expect(AuditEvent::query()->where('action', AuditAction::InvitationAccepted->value)->count())->toBe(1);
});

it('rejects expired invitations and permits an independently issued replacement', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $invitee = User::factory()->create();
    $first = sendTestInvitation($owner, $org, $invitee->email);
    $this->travel(8)->days();

    expect(fn () => app(AcceptOrganizationInvitation::class)->execute($invitee, OrganizationInvitationToken::forNonce($first->token_nonce)))
        ->toThrow(ModelNotFoundException::class);
    $replacement = sendTestInvitation($owner, $org, $invitee->email);
    expect($replacement->id)->not->toBe($first->id);
    expect($first->fresh()->revoked_at)->not->toBeNull();
    expect($replacement->isPending())->toBeTrue();
});

it('prevents unauthorized invitation changes and foreign invitation IDs', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $viewer = User::factory()->create();
    addTestMember($org, $viewer, Role::Viewer);
    $other = createTestOrganization($owner, 'Second Workspace');
    $invitation = sendTestInvitation($owner, $other, 'invitee@example.test');

    expect(fn () => sendTestInvitation($viewer, $org, 'viewer-created@example.test'))->toThrow(AuthorizationException::class);
    expect(fn () => sendTestInvitation($owner, $org, 'owner-created@example.test', Role::Owner))->toThrow(AuthorizationException::class);
    expect(fn () => app(TenantContext::class)->runForMember($owner, $org->id, fn () => app(RevokeOrganizationInvitation::class)->execute($owner, $invitation->id)))
        ->toThrow(ModelNotFoundException::class);
    expect($invitation->fresh()->isPending())->toBeTrue();
    $this->assertDatabaseCount('organization_invitations', 1);
});

it('revokes an invitation within its organization and records the decision', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $invitee = User::factory()->create();
    $invitation = sendTestInvitation($owner, $org, $invitee->email);
    $token = OrganizationInvitationToken::forNonce($invitation->token_nonce);

    app(TenantContext::class)->runForMember($owner, $org->id, fn () => app(RevokeOrganizationInvitation::class)->execute($owner, $invitation->id));

    expect($invitation->fresh()->revoked_at)->not->toBeNull();
    expect(fn () => app(AcceptOrganizationInvitation::class)->execute($invitee, $token))->toThrow(ModelNotFoundException::class);
    $this->assertDatabaseMissing('organization_memberships', ['organization_id' => $org->id, 'user_id' => $invitee->id]);
    $this->assertDatabaseHas('audit_events', ['actor_user_id' => $owner->id, 'organization_id' => $org->id, 'action' => AuditAction::InvitationRevoked->value]);
});

it('scopes invitation jobs, skips redelivery, and clears context on success and failure', function (): void {
    Notification::fake();
    Queue::fake();
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $other = createTestOrganization($owner, 'Second Workspace');
    $invitation = sendTestInvitation($owner, $org, 'invited@example.test');
    $scope = app(TenantContext::class);

    $job = new SendOrganizationInvitation($org->id, $invitation->id);
    $scopeMiddleware = new EstablishTenantContext($org->id);
    $scopeMiddleware->handle($job, fn (SendOrganizationInvitation $job) => $job->handle($scope));
    $scopeMiddleware->handle($job, fn (SendOrganizationInvitation $job) => $job->handle($scope));
    Notification::assertSentOnDemandTimes(OrganizationInvitationNotice::class, 1);
    expect($invitation->fresh()->delivered_at)->not->toBeNull();
    expect(fn () => $scope->organizationId())->toThrow(AuthorizationException::class);

    $otherScope = new EstablishTenantContext($other->id);
    expect(fn () => $otherScope->handle($job, fn (SendOrganizationInvitation $job) => $job->handle($scope)))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => (new EstablishTenantContext(PHP_INT_MAX))->handle($job, fn () => throw new LogicException('Job reached execution')))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => $scope->organizationId())->toThrow(AuthorizationException::class);

    $scope->runForMember($owner, $org->id, function () use ($scope, $job, $scopeMiddleware, $owner): void {
        $scopeMiddleware->handle($job, function () use ($scope): void {
            expect(fn () => $scope->membership())->toThrow(AuthorizationException::class);
        });
        expect($scope->membership()->user_id)->toBe($owner->id);
    });
});
