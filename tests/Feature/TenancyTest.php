<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Tenancy\Actions\ChangeOrganizationMemberRole;
use App\Modules\Tenancy\Actions\RemoveOrganizationMember;
use App\Modules\Tenancy\Actions\TransferOrganizationOwnership;
use App\Modules\Tenancy\Actions\UpdateOrganization;
use App\Modules\Tenancy\Enums\OrganizationPermission as Permission;
use App\Modules\Tenancy\Enums\OrganizationRole as Role;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('creates an organization and its owner atomically through onboarding', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator)->post('/onboarding', ['name' => 'Atlas Operations'])->assertRedirect();

    $org = Organization::query()->where('name', 'Atlas Operations')->sole();
    expect($org->memberships()->sole()->role)->toBe(Role::Owner);
    $this->assertDatabaseHas('organization_memberships', ['organization_id' => $org->id, 'user_id' => $creator->id, 'role' => 'owner']);
    $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'action' => AuditAction::OrganizationCreated->value]);
});

it('rolls back both organization and membership when the required audit write fails', function (): void {
    $creator = User::factory()->create();
    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT reject_creation_for_test CHECK (action <> 'organization.created')");

    expect(fn () => createTestOrganization($creator))->toThrow(QueryException::class);
    $this->assertDatabaseCount('organizations', 0);
    $this->assertDatabaseCount('organization_memberships', 0);
    $this->assertDatabaseCount('audit_events', 0);
});

it('rejects duplicate memberships and a second owner in PostgreSQL', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $org = createTestOrganization($owner);

    expect(fn () => addTestMember($org, $owner, Role::Viewer))->toThrow(UniqueConstraintViolationException::class);
    expect(fn () => addTestMember($org, $other, Role::Owner))->toThrow(UniqueConstraintViolationException::class);
    expect($org->memberships()->count())->toBe(1);
});

it('rejects an ownerless organization or deletion of its only owner at PostgreSQL commit', function (): void {
    expect(fn () => DB::transaction(fn () => Organization::query()->create(['name' => 'Ownerless'])))
        ->toThrow(PDOException::class, 'organizations_requires_owner');
    $this->assertDatabaseCount('organizations', 0);

    $org = createTestOrganization(User::factory()->create());
    expect(fn () => DB::transaction(fn () => $org->memberships()->delete()))
        ->toThrow(PDOException::class, 'organizations_requires_owner');
    expect($org->memberships()->sole()->role)->toBe(Role::Owner);
});

it('transfers ownership atomically and persists an audit event', function (): void {
    $owner = User::factory()->create();
    $recipient = User::factory()->create();
    $org = createTestOrganization($owner);
    $member = addTestMember($org, $recipient, Role::Analyst);

    app(TenantContext::class)->runForMember($owner, $org->id, fn () => app(TransferOrganizationOwnership::class)->execute($owner, $member->id));

    expect($member->fresh()->role)->toBe(Role::Owner);
    expect($org->memberships()->where('user_id', $owner->id)->sole()->role)->toBe(Role::Admin);
    expect($org->memberships()->where('role', Role::Owner->value)->count())->toBe(1);
    $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'action' => AuditAction::OwnershipTransferred->value]);
});

it('protects the owner role from removal, demotion, and unauthorized transfer or assignment', function (): void {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $org = createTestOrganization($owner);
    $ownerMembership = $org->memberships()->sole();
    $adminMembership = addTestMember($org, $admin, Role::Admin);
    $context = app(TenantContext::class);

    $context->runForMember($admin, $org->id, function () use ($admin, $ownerMembership, $adminMembership): void {
        expect(fn () => app(RemoveOrganizationMember::class)->execute($admin, $ownerMembership->id))->toThrow(AuthorizationException::class);
        expect(fn () => app(ChangeOrganizationMemberRole::class)->execute($admin, $ownerMembership->id, Role::Viewer))->toThrow(AuthorizationException::class);
        expect(fn () => app(ChangeOrganizationMemberRole::class)->execute($admin, $adminMembership->id, Role::Owner))->toThrow(AuthorizationException::class);
        expect(fn () => app(TransferOrganizationOwnership::class)->execute($admin, $adminMembership->id))->toThrow(AuthorizationException::class);
    });

    expect($ownerMembership->fresh()->role)->toBe(Role::Owner);
    $this->assertDatabaseCount('audit_events', 1);
});

it('assigns and removes permitted members with organization-scoped audit history', function (): void {
    $org = createTestOrganization(User::factory()->create());
    $admin = User::factory()->create();
    addTestMember($org, $admin, Role::Admin);
    $member = addTestMember($org, User::factory()->create(), Role::Viewer);

    app(TenantContext::class)->runForMember($admin, $org->id, function () use ($admin, $member): void {
        expect(app(ChangeOrganizationMemberRole::class)->execute($admin, $member->id, Role::Analyst)->role)->toBe(Role::Analyst);
        app(RemoveOrganizationMember::class)->execute($admin, $member->id);
    });

    $this->assertDatabaseMissing('organization_memberships', ['id' => $member->id]);
    $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'action' => AuditAction::MemberRoleChanged->value]);
    $this->assertDatabaseHas('audit_events', ['organization_id' => $org->id, 'action' => AuditAction::MemberRemoved->value]);
});

it('scopes direct access and changes to the selected membership', function (): void {
    $actor = User::factory()->create();
    $first = createTestOrganization($actor, 'First Workspace');
    $second = createTestOrganization(User::factory()->create(), 'Second Workspace');
    $foreignOwner = $second->memberships()->sole();
    $context = app(TenantContext::class);

    expect(fn () => $context->runForMember($actor, $second->id, fn () => null))->toThrow(AuthorizationException::class);
    $context->runForMember($actor, $first->id, function () use ($actor, $foreignOwner): void {
        expect(fn () => app(RemoveOrganizationMember::class)->execute($actor, $foreignOwner->id))->toThrow(ModelNotFoundException::class);
    });

    $this->actingAs($actor)->get('/app/'.$second->id)->assertNotFound();
    $this->get('/app/'.$second->id.'/settings')->assertNotFound();
    $this->get('/app/'.$first->id)->assertOk();

    addTestMember($second, $actor, Role::Viewer);
    $this->get('/app/'.$second->id)->assertOk();
    expect($context->runForMember($actor, $first->id, fn () => $context->membership()->role))->toBe(Role::Owner);
    expect($context->runForMember($actor, $second->id, fn () => $context->membership()->role))->toBe(Role::Viewer);
    expect(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
});

it('fails closed outside a tenant context and clears the scope on failure', function (): void {
    $actor = User::factory()->create();
    $first = createTestOrganization($actor);
    $second = createTestOrganization($actor);
    $context = app(TenantContext::class);

    expect(fn () => app(UpdateOrganization::class)->execute($actor, 'Outside scope'))->toThrow(AuthorizationException::class);
    expect(fn () => $context->runForMember($actor, $first->id, fn () => $context->runForMember($actor, $second->id, fn () => null)))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $context->organizationId())->toThrow(AuthorizationException::class);
    expect($context->runForOrganization($second->id, fn () => $context->organizationId()))->toBe($second->id);
    expect(fn () => $context->organizationId())->toThrow(AuthorizationException::class);
});

it('maps the initial operation permissions per role', function (): void {
    foreach (Permission::cases() as $permission) {
        expect(Role::Owner->allows($permission))->toBeTrue();
    }

    expect(Role::Admin->allows(Permission::ManageMembers))->toBeTrue()
        ->and(Role::Admin->allows(Permission::ReverseReconciliation))->toBeTrue()
        ->and(Role::Admin->allows(Permission::ManageSubscription))->toBeFalse()
        ->and(Role::Admin->allows(Permission::TransferOwnership))->toBeFalse()
        ->and(Role::Analyst->allows(Permission::ImportFinancialRecords))->toBeTrue()
        ->and(Role::Analyst->allows(Permission::ConfirmManualMatches))->toBeTrue()
        ->and(Role::Analyst->allows(Permission::ReverseReconciliation))->toBeFalse()
        ->and(Role::Viewer->allows(Permission::ViewFinancialRecords))->toBeTrue()
        ->and(Role::Viewer->allows(Permission::ExecuteReconciliation))->toBeFalse()
        ->and(Role::Viewer->allows(Permission::ManageMembers))->toBeFalse();
});

it('separates platform and tenant permissions for panels and Horizon', function (): void {
    $owner = User::factory()->create();
    $org = createTestOrganization($owner);
    $ordinary = User::factory()->create();
    $platform = User::factory()->platformAdministrator()->create();
    $unverified = User::factory()->unverified()->platformAdministrator()->create();

    $this->actingAs($ordinary)->get('/admin')->assertForbidden();
    $this->actingAs($owner)->get('/admin')->assertForbidden();
    $this->get('/admin/horizon')->assertForbidden();
    $this->actingAs($unverified)->get('/admin')->assertRedirect(route('verification.notice'));
    $this->get('/admin/horizon')->assertRedirect(route('verification.notice'));
    $this->actingAs($platform)->get('/admin')->assertOk();
    $this->get('/admin/organizations')->assertOk();
    $this->get('/admin/users')->assertOk();
    $this->get('/admin/memberships')->assertOk();
    $this->get('/admin/horizon')->assertOk();
    $this->get('/app/'.$org->id)->assertNotFound();
    expect(fn () => app(TenantContext::class)->runForMember($platform, $org->id, fn () => null))->toThrow(AuthorizationException::class);
});
