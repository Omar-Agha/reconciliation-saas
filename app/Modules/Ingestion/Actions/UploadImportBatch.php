<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Storage\EvidenceDigest;
use App\Modules\Ingestion\Storage\EvidenceException;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use App\Modules\Ingestion\Storage\UnreferencedEvidence;
use App\Modules\Ingestion\Storage\ValidateOriginalUpload;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class UploadImportBatch
{
    public function __construct(
        private TenantContext $context,
        private OrganizationAccess $access,
        private ValidateOriginalUpload $validate,
        private EvidenceStorage $storage,
        private UnreferencedEvidence $orphans,
        private RecordAuditEvent $audit,
    ) {}

    public function execute(User $actor, int $organizationId, int $sourceId, UploadedFile $file): UploadImportResult
    {
        return $this->context->runForMember($actor, $organizationId, function () use ($actor, $organizationId, $sourceId, $file): UploadImportResult {
            Gate::forUser($actor)->authorize('create', ImportBatch::class);
            $this->activeSource($organizationId, $sourceId);

            $limit = (int) config('ingestion.max_upload_bytes');
            $format = $this->validate->execute($file, $limit);
            $stream = @fopen($file->getPathname(), 'rb');

            if ($stream === false) {
                throw new EvidenceException(EvidenceFailure::Unreadable);
            }

            $disk = (string) config('ingestion.disk');
            $key = 'originals/'.$organizationId.'/'.Str::uuid();
            $verified = false;
            $result = null;

            try {
                $digest = EvidenceDigest::read($stream, $limit);

                if ($digest->bytes < 1 || ! rewind($stream)) {
                    throw new EvidenceException(EvidenceFailure::Unreadable);
                }

                $result = DB::transaction(function () use ($actor, $organizationId, $sourceId, $file, $format, $stream, $digest, $disk, $key, &$verified): UploadImportResult {
                    // Cleanup takes the same object lock. Organization and source locks are acquired after storage verification.
                    $this->orphans->lock($disk, $key);
                    $this->storage->write($disk, $key, $stream, $digest);
                    $verified = true;

                    return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization) use ($actor, $organizationId, $sourceId, $file, $format, $digest, $disk, $key): UploadImportResult {
                        $this->activeSource($organizationId, $sourceId, lock: true);
                        $now = now();
                        $identity = ['organization_id' => $organizationId, 'data_source_id' => $sourceId, 'file_sha256' => $digest->sha256];
                        $inserted = DB::table('import_batches')->insertOrIgnore($identity + [
                            'uploaded_by_user_id' => $actor->id,
                            'original_filename' => $file->getClientOriginalName(),
                            'file_format' => $format->value,
                            'file_size' => $digest->bytes,
                            'storage_disk' => $disk,
                            'object_key' => $key,
                            'uploaded_at' => $now,
                            'status' => ImportBatchStatus::Uploaded->value,
                            'evidence_check_due_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $batch = ImportBatch::query()->where($identity)->firstOrFail();

                        if ($batch->file_size !== $digest->bytes) {
                            throw new EvidenceException(EvidenceFailure::Mismatch);
                        }

                        if ($inserted === 1) {
                            $this->audit->execute(AuditAction::ImportBatchCreated, $batch, $actor, $organization);
                        }

                        return new UploadImportResult($batch, $inserted === 1);
                    });
                });

                return $result;
            } catch (QueryException) {
                throw new RuntimeException(__('The upload could not be registered.'));
            } finally {
                fclose($stream);

                if ($verified && ! $result?->created) {
                    $this->orphans->discard($disk, $key);
                }
            }
        });
    }

    private function activeSource(int $organizationId, int $sourceId, bool $lock = false): void
    {
        $query = DataSource::query()->where('organization_id', $organizationId);

        if ($lock) {
            $query->lockForUpdate();
        }

        if (! $query->findOrFail($sourceId)->isActive()) {
            throw ValidationException::withMessages(['file' => __('Choose an active data source.')]);
        }
    }
}
