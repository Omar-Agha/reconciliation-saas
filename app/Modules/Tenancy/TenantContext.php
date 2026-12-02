<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Models\User;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;

final class TenantContext
{
    private ?Organization $organization = null;

    private ?OrganizationMembership $membership = null;

    public function organization(): Organization
    {
        return $this->organization ?? throw new AuthorizationException(__('Organization context is required.'));
    }

    public function organizationId(): int
    {
        return $this->organization()->id;
    }

    public function membership(): OrganizationMembership
    {
        return $this->membership ?? throw new AuthorizationException(__('Organization membership is required.'));
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function runForMember(User $actor, int $organizationId, Closure $callback): mixed
    {
        if (! $actor->hasVerifiedEmail()) {
            throw new AuthorizationException(__('A verified email address is required.'));
        }

        if ($this->organization !== null) {
            $this->assertScope($organizationId, $actor->id);

            return $callback();
        }

        $membership = OrganizationMembership::query()
            ->where('organization_id', $organizationId)
            ->where('user_id', $actor->id)
            ->with('organization')
            ->first();

        if ($membership === null) {
            throw new AuthorizationException(__('Organization membership is required.'));
        }

        return $this->run($membership->organization, $membership, $callback);
    }

    /**
     * For trusted background operations with no user membership authority.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function runForOrganization(int $organizationId, Closure $callback): mixed
    {
        if ($this->organization !== null && $this->organization->id !== $organizationId) {
            throw new AuthorizationException(__('The organization context cannot change during an operation.'));
        }

        return $this->run($this->organization ?? Organization::query()->findOrFail($organizationId), null, $callback);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function run(Organization $organization, ?OrganizationMembership $membership, Closure $callback): mixed
    {
        $previousOrganization = $this->organization;
        $previousMembership = $this->membership;
        $this->organization = $organization;
        $this->membership = $membership;

        try {
            return $callback();
        } finally {
            $this->organization = $previousOrganization;
            $this->membership = $previousMembership;
        }
    }

    private function assertScope(int $organizationId, ?int $userId): void
    {
        if ($this->organizationId() !== $organizationId || $this->membership?->user_id !== $userId) {
            throw new AuthorizationException(__('The organization context cannot change during an operation.'));
        }
    }
}
