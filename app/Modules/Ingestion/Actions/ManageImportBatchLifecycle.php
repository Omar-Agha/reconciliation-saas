<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Queries\ImportBatchQuery;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class ManageImportBatchLifecycle
{
    public function __construct(
        private OrganizationAccess $access,
        private ImportBatchQuery $query,
        private EvidenceStorage $storage,
        private RecordAuditEvent $audit,
    ) {}

    public function cancel(User $actor, int $batchId): ImportBatch
    {
        return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization) use ($actor, $batchId): ImportBatch {
            $batch = ImportBatch::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($batchId);
            Gate::forUser($actor)->authorize('cancel', $batch);

            if ($batch->status === ImportBatchStatus::Cancelled) {
                return $batch;
            }

            if (! $batch->status->canCancel()) {
                throw ValidationException::withMessages(['batch' => __('This import batch cannot be cancelled.')]);
            }

            $batch->status = ImportBatchStatus::Cancelled;
            $batch->processing_revision++;
            $batch->evidence_check_due_at = null;
            $batch->failure_code = null;
            $batch->save();
            $this->audit->execute(AuditAction::ImportBatchCancelled, $batch, $actor, $organization);

            return $batch;
        });
    }

    public function retry(User $actor, int $batchId): ImportBatch
    {
        $observed = $this->query->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('retry', $observed);

        if (! $observed->status->canRetry()) {
            throw ValidationException::withMessages(['batch' => __('Only failed or cancelled import batches can be retried.')]);
        }

        $this->storage->verify($observed);

        return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization) use ($actor, $observed): ImportBatch {
            $source = DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($observed->data_source_id);
            $batch = ImportBatch::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($observed->id);
            Gate::forUser($actor)->authorize('retry', $batch);

            if (! $source->isActive()) {
                throw ValidationException::withMessages(['batch' => __('Restore the data source before retrying this import.')]);
            }

            if ($batch->processing_revision !== $observed->processing_revision || ! $batch->status->canRetry()) {
                throw ValidationException::withMessages(['batch' => __('The import batch changed. Refresh it before retrying.')]);
            }

            $batch->status = ImportBatchStatus::Uploaded;
            $batch->processing_revision++;
            $batch->evidence_check_due_at = null;
            $batch->evidence_verified_at = now()->toImmutable();
            $batch->failure_code = null;
            $batch->save();
            $this->audit->execute(AuditAction::ImportBatchRetried, $batch, $actor, $organization);

            return $batch;
        });
    }
}
