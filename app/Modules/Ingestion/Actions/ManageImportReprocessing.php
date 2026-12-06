<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditEvent;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ReprocessingReason;
use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\OrganizationAccess;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ManageImportReprocessing
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit) {}

    public function start(
        User $actor, int $sourceId, int $batchId, int $baseRevision, int $workflowRevision,
        string $requestId, ReprocessingReason $reason, bool $confirmed,
    ): ImportBatch {
        $requestId = $this->confirmedRequest($requestId, $confirmed);

        return $this->underLock($actor, $sourceId, $batchId, function (Organization $organization, DataSource $source, ImportBatch $batch) use (
            $actor, $baseRevision, $workflowRevision, $requestId, $reason,
        ): ImportBatch {
            $previous = AuditEvent::query()->where('organization_id', $organization->id)->where('action', AuditAction::ImportReprocessingStarted->value)
                ->where('target_type', $batch->getMorphClass())->where('target_id', (string) $batch->id)
                ->whereRaw("metadata->>'request_id' = ?", [$requestId])->first();
            if ($previous !== null) {
                if ($previous->actor_user_id !== $actor->id || ($previous->metadata['base_revision'] ?? null) !== $baseRevision
                    || ($previous->metadata['workflow_revision'] ?? null) !== $workflowRevision || ($previous->metadata['reason'] ?? null) !== $reason->value) {
                    $this->stale();
                }

                return $batch;
            }

            $publication = $batch->currentPublication();
            if ($batch->reprocess_request_id !== null || $batch->published_revision !== $baseRevision
                || $batch->processing_revision !== $workflowRevision || $publication?->parser_version !== ParserProfile::LEGACY_VERSION) {
                $this->stale();
            }
            if (! $this->canStart($batch, $source)) {
                throw ValidationException::withMessages(['batch' => __('This import is unavailable for reprocessing.')]);
            }

            $batch->reprocess_request_id = $requestId;
            $batch->reprocess_base_revision = $baseRevision;
            $batch->reprocess_requested_revision = $workflowRevision;
            $batch->reprocess_parser_version = ParserProfile::FINANCIAL_BLANK_VERSION;
            $batch->reprocess_parser_config = $publication->parser_config;
            $batch->reprocess_requested_by_user_id = $actor->id;
            $batch->reprocess_requested_at = now()->toImmutable();
            $batch->reprocess_reason = $reason;
            $batch->current_validation_id = null;
            $this->schedule($batch);
            $batch->save();

            $this->audit->execute(AuditAction::ImportReprocessingStarted, $batch, $actor, $organization, $batch->reprocessingAudit() + [
                'workflow_revision' => $workflowRevision, 'reason' => $reason->value, 'parser_version' => ParserProfile::FINANCIAL_BLANK_VERSION,
            ]);

            return $batch;
        });
    }

    public function retry(User $actor, int $sourceId, int $batchId, string $requestId, int $expectedRevision, bool $confirmed): ImportBatch
    {
        return $this->recover($actor, $sourceId, $batchId, $requestId, $expectedRevision, $confirmed, AuditAction::ImportReprocessingRetried);
    }

    public function cancel(User $actor, int $sourceId, int $batchId, string $requestId, int $expectedRevision, bool $confirmed): ImportBatch
    {
        return $this->recover($actor, $sourceId, $batchId, $requestId, $expectedRevision, $confirmed, AuditAction::ImportReprocessingCancelled);
    }

    public function resumeMapping(User $actor, int $sourceId, int $batchId, string $requestId, int $expectedRevision, bool $confirmed): ImportBatch
    {
        return $this->recover($actor, $sourceId, $batchId, $requestId, $expectedRevision, $confirmed, AuditAction::ImportReprocessingReturnedToMapping);
    }

    private function recover(
        User $actor, int $sourceId, int $batchId, string $requestId, int $expectedRevision, bool $confirmed, AuditAction $audit,
    ): ImportBatch {
        $requestId = $this->confirmedRequest($requestId, $confirmed);

        return $this->underLock($actor, $sourceId, $batchId, function (Organization $organization, DataSource $source, ImportBatch $batch) use (
            $actor, $requestId, $expectedRevision, $audit,
        ): ImportBatch {
            if ($batch->reprocess_request_id !== $requestId || $batch->processing_revision !== $expectedRevision
                || $batch->published_revision !== $batch->reprocess_base_revision) {
                $this->stale();
            }
            if ($audit === AuditAction::ImportReprocessingCancelled) {
                if ($batch->status !== ImportBatchStatus::Parsing) {
                    $this->stale();
                }
                ImportRow::query()->staged($batch)->delete();
                $batch->clearParsingLease();
                $batch->status = ImportBatchStatus::Cancelled;
                $batch->processing_revision++;
            } else {
                if (! $batch->status->canRetry() || ! $source->isActive()) {
                    throw ValidationException::withMessages(['batch' => __('Recovery requires a failed or cancelled request and an active data source.')]);
                }
                if ($audit === AuditAction::ImportReprocessingRetried) {
                    $this->schedule($batch);
                } else {
                    $batch->status = ImportBatchStatus::AwaitingMapping;
                    $batch->processing_revision++;
                }
            }

            $metadata = $batch->reprocessingAudit();
            if ($audit === AuditAction::ImportReprocessingReturnedToMapping) {
                $batch->clearReprocessing();
            }
            $batch->failure_code = null;
            $batch->save();
            $this->audit->execute($audit, $batch, $actor, $organization, $metadata);

            return $batch;
        });
    }

    /** Visibility check for a scoped batch. The write action also verifies the publication and locked revisions. */
    public function canStart(ImportBatch $batch, DataSource $source): bool
    {
        return config('ingestion.reprocessing.enabled') && $source->isActive() && $batch->confirmed_at === null
            && $batch->reprocess_request_id === null && $batch->published_revision !== null && $batch->parser_version === ParserProfile::LEGACY_VERSION
            && $this->eligible($batch) && ! $batch->validations()->where('status', ValidationStatus::Pending->value)->exists();
    }

    public static function allowsRole(OrganizationRole $role): bool
    {
        return in_array($role, [OrganizationRole::Owner, OrganizationRole::Admin], true)
            && $role->allows(OrganizationPermission::ImportFinancialRecords);
    }

    private function eligible(ImportBatch $batch): bool
    {
        if ($batch->status === ImportBatchStatus::AwaitingMapping) {
            return true;
        }

        return $batch->status === ImportBatchStatus::Failed
            && in_array($batch->failure_code, [ValidationFailure::Limit, ValidationFailure::Infrastructure], true)
            && $batch->validations()->where('id', $batch->current_validation_id)->where('parsing_revision', $batch->published_revision)
                ->where('revision', $batch->processing_revision - 1)->where('status', ValidationStatus::Failed->value)->exists();
    }

    private function schedule(ImportBatch $batch): void
    {
        $batch->reprocess_revision = ++$batch->processing_revision;
        $batch->failure_code = null;
        $batch->clearParsingLease();
        $batch->scheduleParsing();
    }

    /** @param Closure(Organization, DataSource, ImportBatch): ImportBatch $operation */
    private function underLock(User $actor, int $sourceId, int $batchId, Closure $operation): ImportBatch
    {
        return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization, OrganizationMembership $member) use (
            $actor, $sourceId, $batchId, $operation,
        ): ImportBatch {
            if (! self::allowsRole($member->role)
                || ! User::query()->sharedLock()->findOrFail($actor->id)->hasVerifiedEmail()) {
                throw new AuthorizationException;
            }
            $scope = ['organization_id' => $organization->id];
            $source = DataSource::query()->where($scope)->lockForUpdate()->findOrFail($sourceId);
            $batch = ImportBatch::query()->where($scope + ['data_source_id' => $sourceId])->lockForUpdate()->findOrFail($batchId);

            return $operation($organization, $source, $batch);
        });
    }

    private function confirmedRequest(string $requestId, bool $confirmed): string
    {
        if (! $confirmed || ! Str::isUuid($requestId)) {
            throw ValidationException::withMessages(['batch' => __('Confirm the import reprocessing request.')]);
        }

        return strtolower($requestId);
    }

    private function stale(): never
    {
        throw ValidationException::withMessages(['batch' => __('The import batch changed. Refresh it before reprocessing.')]);
    }
}
