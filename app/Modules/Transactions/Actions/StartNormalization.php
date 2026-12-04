<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\ImportValidationException;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\Models\OrganizationMembership;
use App\Modules\Tenancy\OrganizationAccess;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Models\TransactionSourceContract;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Normalization\DispatchNormalization;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Normalization\NormalizerVersions;
use App\Modules\Transactions\Normalization\PreparedPin;
use App\Modules\Transactions\Queries\NormalizationProgress;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use PDOException;

final readonly class StartNormalization
{
    public function __construct(
        private OrganizationAccess $access,
        private AttestNormalizationMapping $attest,
        private FinancialEvaluators $evaluators,
        private NormalizerVersions $normalizers,
        private CurrencyCatalog $catalog,
        private RecordAuditEvent $audit,
        private DispatchNormalization $dispatch,
    ) {}

    public function execute(
        User $actor,
        int $sourceId,
        int $batchId,
        int $validationId,
        bool $attestStableMapping = false,
        ?int $normalizerVersion = null,
        ?int $catalogEdition = null,
    ): NormalizationProgress {
        try {
            return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords,
                function (Organization $organization, OrganizationMembership $membership) use (
                    $actor, $sourceId, $batchId, $validationId, $attestStableMapping, $normalizerVersion, $catalogEdition,
                ): NormalizationProgress {
                    if (! $actor->fresh()?->hasVerifiedEmail()) {
                        throw new AuthorizationException;
                    }

                    $source = DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($sourceId);
                    $contract = TransactionSourceContract::query()->where('organization_id', $organization->id)
                        ->where('data_source_id', $source->id)->first() ?? throw new NormalizationException;
                    $stable = $contract->identity_mode === TransactionIdentityMode::StableExternal;
                    if ($stable && (! in_array($membership->role, [OrganizationRole::Owner, OrganizationRole::Admin], true)
                        || ! $membership->role->allows(OrganizationPermission::ManageDataSources))) {
                        throw new AuthorizationException;
                    }
                    if ($stable !== $attestStableMapping) {
                        throw new NormalizationException;
                    }

                    $scoped = NormalizationExecution::query()->where('organization_id', $organization->id);
                    $scoped->where('data_source_id', $sourceId);
                    $existing = (clone $scoped)->where('import_batch_id', $batchId)->lockForUpdate()->first();
                    if ($existing !== null) {
                        if ($existing->import_validation_id !== $validationId
                            || ($normalizerVersion !== null && $existing->normalizer_version !== $normalizerVersion)
                            || ($catalogEdition !== null && $existing->catalog_version !== $catalogEdition)) {
                            throw new NormalizationException;
                        }

                        return NormalizationProgress::fromExecution($existing);
                    }
                    if (! $source->isActive()) {
                        throw new NormalizationException;
                    }

                    $batch = ImportBatch::query()->where('organization_id', $organization->id)
                        ->where('data_source_id', $sourceId)->findOrFail($batchId);
                    [$pin, $expectedCount] = $this->prepared($batch, $validationId);
                    $version = $this->normalizers->currentVersion;
                    $edition = $this->catalog->currentEdition;
                    if (($normalizerVersion !== null && $version !== $normalizerVersion)
                        || ($catalogEdition !== null && $edition !== $catalogEdition)) {
                        throw new NormalizationException;
                    }
                    $this->normalizers->resolve($version);
                    if (! $this->catalog->supports($edition)) {
                        throw new NormalizationException(NormalizationFailure::CatalogUnavailable);
                    }

                    // The attestation action rechecks role, source, and the exact mapping in this same transaction.
                    $attestation = $stable ? $this->attest->execute($actor, $pin, $attestStableMapping) : null;
                    $sequence = (int) $scoped->max('source_sequence') + 1;
                    $id = DB::table('normalization_executions')->insertGetId([
                        'organization_id' => $organization->id,
                        'data_source_id' => $sourceId,
                        'import_batch_id' => $batchId,
                        'parsing_revision' => $pin->parsingRevision,
                        'import_validation_id' => $validationId,
                        'source_sequence' => $sequence,
                        'normalizer_version' => $version,
                        'catalog_version' => $edition,
                        'requested_by_user_id' => $actor->id,
                        'requested_at' => DB::raw('clock_timestamp()'),
                        'mapping_attested_by_user_id' => $attestation?->actorId,
                        'mapping_attested_at' => $attestation?->attestedAt->format('Y-m-d H:i:s.uP'),
                        'expected_row_count' => $expectedCount,
                        'work_revision' => 1,
                        'available_at' => DB::raw('clock_timestamp()'),
                        'next_dispatch_at' => DB::raw('clock_timestamp()'),
                    ]);

                    $execution = $scoped->findOrFail($id);
                    $this->audit->execute(AuditAction::NormalizationRequested, $execution, $actor, $organization, [
                        'data_source_id' => $sourceId, 'import_batch_id' => $batchId, 'validation_id' => $validationId,
                        'work_revision' => 1, 'normalizer_version' => $version, 'catalog_version' => $edition,
                    ]);
                    $this->dispatch->reserve($execution);

                    return NormalizationProgress::fromExecution($execution);
                });
        } catch (PDOException $failure) {
            throw NormalizationStorageException::fromDatabase($failure);
        }
    }

    /** @return array{PreparedPin, int} */
    private function prepared(ImportBatch $batch, int $validationId): array
    {
        $revision = $batch->published_revision;
        $count = $batch->parser_metadata['record_count'] ?? null;
        if ($batch->status !== ImportBatchStatus::Prepared || $revision === null || $batch->parser_version === null
            || $batch->current_validation_id !== $validationId || $batch->evidence_verified_at === null
            || $batch->confirmed_at === null || $batch->confirmed_by_user_id === null
            || ! is_int($count) || $count < 1 || $count > 99999) {
            throw new NormalizationException;
        }

        $validation = $batch->validations()->where('data_source_id', $batch->data_source_id)->find($validationId);
        if ($validation === null || $validation->status !== ValidationStatus::Passed
            || $validation->parsing_revision !== $revision || $validation->revision !== $batch->processing_revision
            || ($validation->summary['valid'] ?? null) !== $count || ($validation->summary['inspected'] ?? null) !== $count
            || ($validation->summary['invalid'] ?? null) !== 0 || ($validation->summary['blocking_errors'] ?? null) !== 0) {
            throw new NormalizationException;
        }

        try {
            $mapping = $this->evaluators->pinnedMapping($validation);
            $this->evaluators->resolve($validation->validator_version, $mapping['bindings'], $validation->effective_settings);
        } catch (ImportValidationException) {
            throw new NormalizationException;
        }

        return [new PreparedPin(
            $batch->organization_id, $batch->data_source_id, $batch->id, $validation->id, $revision, $validation->validator_version,
        ), $count];
    }
}
