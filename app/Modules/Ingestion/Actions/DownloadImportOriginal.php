<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Ingestion\Queries\ImportBatchQuery;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Throwable;

final readonly class DownloadImportOriginal
{
    public function __construct(
        private TenantContext $context,
        private ImportBatchQuery $query,
        private EvidenceStorage $storage,
        private OrganizationAccess $access,
        private RecordAuditEvent $audit,
    ) {}

    public function execute(User $actor, int $organizationId, int $batchId): OriginalEvidenceDownload
    {
        return $this->context->runForMember($actor, $organizationId, function () use ($actor, $batchId): OriginalEvidenceDownload {
            $batch = $this->query->forActor($actor)->findOrFail($batchId);
            Gate::forUser($actor)->authorize('download', $batch);
            $stream = $this->storage->verifiedSnapshot($batch);

            try {
                $this->access->mutate($actor, OrganizationPermission::DownloadOriginalEvidence, function (Organization $organization) use ($actor, $batch): void {
                    $this->audit->execute(AuditAction::ImportOriginalDownloaded, $batch, $actor, $organization);
                });

                $base = pathinfo($batch->original_filename, PATHINFO_FILENAME);
                $safe = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $base) ?? '';
                $safe = trim(substr($safe, 0, 100), '._-');

                return new OriginalEvidenceDownload($stream, ($safe ?: 'original').'.'.$batch->file_format->value, $batch->file_size);
            } catch (Throwable $exception) {
                fclose($stream);

                throw $exception;
            }
        });
    }
}
