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
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Queries\ImportBatchQuery;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use App\Modules\Ingestion\Validation\ValidationWork;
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
            $this->requireOrdinaryLifecycle($batch);

            if ($batch->status === ImportBatchStatus::Cancelled) {
                return $batch;
            }

            if (! $batch->status->canCancel()) {
                throw ValidationException::withMessages(['batch' => __('This import batch cannot be cancelled.')]);
            }

            if ($batch->status === ImportBatchStatus::Parsing) {
                ImportRow::query()->staged($batch)->delete();
            }
            if ($batch->status === ImportBatchStatus::Validating) {
                ValidationWork::interrupt($batch, ValidationStatus::Cancelled);
            }
            $batch->clearParsingLease();
            $batch->status = ImportBatchStatus::Cancelled;
            $batch->processing_revision++;
            $batch->evidence_check_due_at = null;
            $batch->failure_code = null;
            $batch->save();
            $this->audit->execute(AuditAction::ImportBatchCancelled, $batch, $actor, $organization, ['validation_id' => $batch->current_validation_id]);

            return $batch;
        });
    }

    public function retry(User $actor, int $batchId, bool $resetProfile = false): ImportBatch
    {
        $observed = $this->query->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('retry', $observed);
        $this->requireOrdinaryLifecycle($observed);

        if (! $observed->status->canRetry()) {
            throw ValidationException::withMessages(['batch' => __('Only failed or cancelled import batches can be retried.')]);
        }

        $this->storage->verify($observed);

        return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization) use ($actor, $observed, $resetProfile): ImportBatch {
            $source = DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($observed->data_source_id);
            $batch = ImportBatch::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($observed->id);
            Gate::forUser($actor)->authorize('retry', $batch);
            $this->requireOrdinaryLifecycle($batch);

            if (! $source->isActive()) {
                throw ValidationException::withMessages(['batch' => __('Restore the data source before retrying this import.')]);
            }

            if ($batch->processing_revision !== $observed->processing_revision || ! $batch->status->canRetry()) {
                throw ValidationException::withMessages(['batch' => __('The import batch changed. Refresh it before retrying.')]);
            }

            if ($batch->published_revision !== null) {
                $previous = $batch->validations()->find($batch->current_validation_id);
                if (! $resetProfile && $previous !== null && in_array($previous->status, [ValidationStatus::Failed, ValidationStatus::Cancelled], true)) {
                    ValidationWork::retry($batch, $previous, $actor);
                } else {
                    $batch->status = ImportBatchStatus::AwaitingMapping;
                    $batch->processing_revision++;
                    $batch->failure_code = null;
                }
                $batch->save();
                $this->audit->execute(AuditAction::ImportBatchRetried, $batch, $actor, $organization, ['validation_id' => $batch->current_validation_id]);

                return $batch;
            }
            $batch->status = ImportBatchStatus::Uploaded;
            if ($resetProfile) {
                $batch->parser_config = null;
                $batch->parser_version = null;
            } elseif ($batch->parser_config !== null) {
                $batch->scheduleParsing();
            }
            $batch->processing_revision++;
            $batch->evidence_check_due_at = null;
            $batch->evidence_verified_at = now()->toImmutable();
            $batch->failure_code = null;
            $batch->save();
            $this->audit->execute(AuditAction::ImportBatchRetried, $batch, $actor, $organization);

            return $batch;
        });
    }

    private function requireOrdinaryLifecycle(ImportBatch $batch): void
    {
        if ($batch->reprocess_request_id !== null) {
            throw ValidationException::withMessages(['batch' => __('Use the recovery action for this reprocessing request.')]);
        }
    }
}
