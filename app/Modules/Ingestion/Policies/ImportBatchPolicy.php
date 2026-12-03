<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Policies;

use App\Models\User;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class ImportBatchPolicy
{
    public function __construct(private TenantContext $context) {}

    public function viewAny(User $actor): bool
    {
        return $this->allows($actor, OrganizationPermission::ViewFinancialRecords);
    }

    public function view(User $actor, ImportBatch $batch): bool
    {
        return $this->allows($actor, OrganizationPermission::ViewFinancialRecords, $batch);
    }

    public function create(User $actor): bool
    {
        return $this->allows($actor, OrganizationPermission::ImportFinancialRecords);
    }

    public function parse(User $actor, ImportBatch $batch): bool
    {
        return $this->allows($actor, OrganizationPermission::ImportFinancialRecords, $batch);
    }

    public function validateImport(User $actor, ImportBatch $batch): bool
    {
        return $this->allows($actor, OrganizationPermission::ImportFinancialRecords, $batch);
    }

    public function confirmImport(User $actor, ImportBatch $batch): bool
    {
        return $this->allows($actor, OrganizationPermission::ImportFinancialRecords, $batch);
    }

    public function cancel(User $actor, ImportBatch $batch): bool
    {
        return $this->allows($actor, OrganizationPermission::ImportFinancialRecords, $batch);
    }

    public function retry(User $actor, ImportBatch $batch): bool
    {
        return $this->allows($actor, OrganizationPermission::ImportFinancialRecords, $batch);
    }

    public function download(User $actor, ImportBatch $batch): bool
    {
        return $this->allows($actor, OrganizationPermission::DownloadOriginalEvidence, $batch);
    }

    private function allows(User $actor, OrganizationPermission $permission, ?ImportBatch $batch = null): bool
    {
        try {
            $member = $this->context->membership();
        } catch (AuthorizationException) {
            return false;
        }

        return $actor->hasVerifiedEmail()
            && $actor->id === $member->user_id
            && ($batch === null || $batch->organization_id === $member->organization_id)
            && $member->role->allows($permission);
    }
}
