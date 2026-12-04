<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Models\NormalizationExecution;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class NormalizationStatusQuery
{
    public function __construct(private TenantContext $tenant) {}

    public function find(User $actor, int $sourceId, int $executionId): NormalizationProgress
    {
        $organizationId = $this->tenant->organizationId();
        $member = OrganizationMembership::query()->where('organization_id', $organizationId)->where('user_id', $actor->id)->first();
        if ($this->tenant->membership()->user_id !== $actor->id || ! $actor->fresh()?->hasVerifiedEmail()
            || ! $member?->role->allows(OrganizationPermission::ViewFinancialRecords)) {
            throw new AuthorizationException;
        }

        return NormalizationProgress::fromExecution(NormalizationExecution::query()->where('organization_id', $organizationId)
            ->where('data_source_id', $sourceId)->findOrFail($executionId));
    }
}
