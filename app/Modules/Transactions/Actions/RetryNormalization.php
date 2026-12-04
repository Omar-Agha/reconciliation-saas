<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Normalization\DispatchNormalization;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Queries\NormalizationProgress;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use PDOException;

final readonly class RetryNormalization
{
    public function __construct(
        private OrganizationAccess $access,
        private RecordAuditEvent $audit,
        private DispatchNormalization $dispatch,
    ) {}

    public function execute(User $actor, int $sourceId, int $executionId): NormalizationProgress
    {
        try {
            return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords,
                function (Organization $organization) use ($actor, $sourceId, $executionId): NormalizationProgress {
                    if (! $actor->fresh()?->hasVerifiedEmail()) {
                        throw new AuthorizationException;
                    }

                    DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($sourceId);
                    $scope = NormalizationExecution::query()->where('organization_id', $organization->id)
                        ->where('data_source_id', $sourceId)->whereKey($executionId);
                    $execution = (clone $scope)->lockForUpdate()->firstOrFail();
                    if ($execution->status !== NormalizationStatus::Failed) {
                        throw new NormalizationException;
                    }

                    $scope->update([
                        'status' => NormalizationStatus::Pending->value,
                        'work_revision' => $execution->work_revision + 1,
                        'consecutive_failures' => 0,
                        'failed_at' => null,
                        'failure_code' => null,
                        'lease_token' => null,
                        'lease_until' => null,
                        'claim_start_position' => null,
                        'available_at' => DB::raw('clock_timestamp()'),
                        'next_dispatch_at' => DB::raw('clock_timestamp()'),
                    ]);
                    $execution->refresh();
                    $this->audit->execute(AuditAction::NormalizationRetried, $execution, $actor, $organization, [
                        'work_revision' => $execution->work_revision,
                    ]);
                    $this->dispatch->reserve($execution);

                    return NormalizationProgress::fromExecution($execution);
                });
        } catch (PDOException $failure) {
            throw NormalizationStorageException::fromDatabase($failure);
        }
    }
}
