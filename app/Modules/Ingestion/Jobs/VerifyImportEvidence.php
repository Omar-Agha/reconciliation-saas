<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Jobs;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Storage\EvidenceException;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use App\Modules\Tenancy\Jobs\EstablishTenantContext;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class VerifyImportEvidence implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $organizationId, public readonly int $batchId, public readonly int $revision) {}

    /** @return list<EstablishTenantContext> */
    public function middleware(): array
    {
        return [new EstablishTenantContext($this->organizationId)];
    }

    public function handle(TenantContext $context, EvidenceStorage $storage, RecordAuditEvent $audit): void
    {
        $organization = $context->organization();
        $scope = ['organization_id' => $organization->id, 'id' => $this->batchId];
        $batch = ImportBatch::query()->where($scope)->first();

        if ($organization->id !== $this->organizationId || ! $batch?->awaitsEvidenceCheck($this->revision)) {
            return;
        }

        $failure = null;

        try {
            $storage->verify($batch);
        } catch (EvidenceException $exception) {
            $failure = $exception->failure;
        }

        DB::transaction(function () use ($scope, $organization, $audit, $failure): void {
            $batch = ImportBatch::query()->where($scope)->lockForUpdate()->first();

            if (! $batch?->awaitsEvidenceCheck($this->revision)) {
                return;
            }

            $batch->evidence_check_due_at = null;

            if ($failure === null) {
                $batch->evidence_verified_at = now()->toImmutable();
            } else {
                $batch->status = ImportBatchStatus::Failed;
                $batch->processing_revision++;
                $batch->failure_code = $failure;
            }

            $batch->save();

            if ($failure !== null) {
                $audit->execute(AuditAction::ImportBatchFailed, $batch, organization: $organization, metadata: [
                    'failure_code' => $failure->value,
                ], actorLabel: 'job:verify-import-evidence');
            }
        });
    }
}
