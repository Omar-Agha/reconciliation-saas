<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenancy\Actions\CreateOrganization;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class)->in('Feature');

function createTestOrganization(User $owner, string $name = 'Example Operations'): Organization
{
    return app(CreateOrganization::class)->execute($owner, $name);
}

function addTestMember(Organization $organization, User $user, OrganizationRole $role): OrganizationMembership
{
    return $organization->memberships()->create(['user_id' => $user->id, 'role' => $role]);
}
