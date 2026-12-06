<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ConfirmImport
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function execute(User $actor, int $batchId, int $validationId): ImportBatch
    {
        return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization) use ($actor, $batchId, $validationId): ImportBatch {
            $scope = ['organization_id' => $organization->id];
            $observed = ImportBatch::query()->where($scope)->findOrFail($batchId);
            $source = DataSource::query()->where($scope)->lockForUpdate()->findOrFail($observed->data_source_id);
            $batch = ImportBatch::query()->where($scope)->lockForUpdate()->findOrFail($batchId);
            Gate::forUser($actor)->authorize('confirmImport', $batch);

            if ($batch->current_validation_id !== $validationId) {
                throw ValidationException::withMessages(['validation' => __('The selected validation is no longer current.')]);
            }
            if ($batch->status === ImportBatchStatus::Prepared) {
                return $batch;
            }
            if ($batch->status !== ImportBatchStatus::Ready || ! $source->isActive()) {
                throw ValidationException::withMessages(['batch' => __('Only a ready import from an active source may be prepared.')]);
            }

            $publication = $batch->currentPublication();
            $validation = $batch->validations()->findOrFail($validationId);
            if ($publication === null || $validation->status !== ValidationStatus::Passed || $validation->parsing_revision !== $publication->parsing_revision
                || $validation->revision !== $batch->processing_revision || ($validation->summary['blocking_errors'] ?? null) !== 0
                || ($validation->summary['valid'] ?? 0) < 1) {
                throw ValidationException::withMessages(['validation' => __('The current validation must have data rows and zero blocking errors.')]);
            }

            $batch->status = ImportBatchStatus::Prepared;
            $batch->confirmed_at = now()->toImmutable();
            $batch->confirmed_by_user_id = $actor->id;
            $batch->save();
            $this->audit->execute(AuditAction::ImportBatchPrepared, $batch, $actor, $organization, ['validation_id' => $validation->id]);

            return $batch;
        });
    }
}
