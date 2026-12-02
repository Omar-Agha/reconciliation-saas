<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class CreateOrganization
{
    public function __construct(private RecordAuditEvent $audit) {}

    public function execute(User $actor, string $name): Organization
    {
        if (! $actor->hasVerifiedEmail()) {
            throw new AuthorizationException(__('A verified email address is required.'));
        }

        $name = Organization::validatedName($name);

        return DB::transaction(function () use ($actor, $name): Organization {
            $organization = Organization::query()->create(['name' => $name]);
            $organization->memberships()->create(['user_id' => $actor->id, 'role' => OrganizationRole::Owner]);
            $this->audit->execute(AuditAction::OrganizationCreated, $organization, $actor, $organization);

            return $organization;
        });
    }
}
