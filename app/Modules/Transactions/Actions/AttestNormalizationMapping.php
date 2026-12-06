<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Actions;

use App\Models\User;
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
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Models\TransactionSourceContract;
use App\Modules\Transactions\Normalization\MappingAttestation;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Normalization\PreparedPin;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final readonly class AttestNormalizationMapping
{
    public function __construct(private OrganizationAccess $access, private FinancialEvaluators $evaluators) {}

    public function execute(User $actor, PreparedPin $pin, bool $operatorAssuresIdentityAndFinancialMeaning): MappingAttestation
    {
        try {
            return $this->access->mutate($actor, OrganizationPermission::ManageDataSources,
                function (Organization $organization, OrganizationMembership $membership) use ($actor, $pin, $operatorAssuresIdentityAndFinancialMeaning): MappingAttestation {
                    if ($organization->id !== $pin->organizationId
                        || ! in_array($membership->role, [OrganizationRole::Owner, OrganizationRole::Admin], true)
                        || ! $membership->role->allows(OrganizationPermission::ImportFinancialRecords)) {
                        throw new AuthorizationException;
                    }
                    $source = DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($pin->sourceId);
                    $contract = TransactionSourceContract::query()->where('organization_id', $organization->id)
                        ->where('data_source_id', $source->id)->first();
                    if (! $operatorAssuresIdentityAndFinancialMeaning || ! $source->isActive()
                        || $contract?->identity_mode !== TransactionIdentityMode::StableExternal) {
                        throw new NormalizationException;
                    }

                    $batch = ImportBatch::query()->where('organization_id', $organization->id)
                        ->where('data_source_id', $source->id)->findOrFail($pin->batchId);
                    $validation = $batch->validations()->where('data_source_id', $source->id)->find($pin->validationId);
                    $publication = $validation?->publication();
                    $recordCount = $publication?->record_count;
                    if ($batch->status !== ImportBatchStatus::Prepared || $batch->current_validation_id !== $pin->validationId
                        || $batch->published_revision !== $pin->parsingRevision || $publication?->parsing_revision !== $pin->parsingRevision
                        || $publication->evidence_verified_at === null || $batch->confirmed_at === null || $batch->confirmed_by_user_id === null
                        || ! is_int($recordCount) || $recordCount < 1 || $recordCount > 99999
                        || $validation->status !== ValidationStatus::Passed
                        || $validation->revision !== $batch->processing_revision || $validation->parsing_revision !== $pin->parsingRevision
                        || $validation->validator_version !== $pin->evaluatorVersion || $pin->evaluatorVersion !== 1
                        || ($validation->summary['blocking_errors'] ?? null) !== 0 || ($validation->summary['invalid'] ?? null) !== 0
                        || ($validation->summary['valid'] ?? null) !== $recordCount || ($validation->summary['inspected'] ?? null) !== $recordCount
                        || ($validation->effective_settings['stable_external_id'] ?? null) !== true) {
                        throw new NormalizationException;
                    }

                    try {
                        $mapping = $this->evaluators->pinnedMapping($validation);
                        if (($mapping['settings']['stable_external_id'] ?? null) !== true || ! isset($mapping['bindings']['external_id'])) {
                            throw new NormalizationException;
                        }
                        $this->evaluators->resolve($pin->evaluatorVersion, $mapping['bindings'], $validation->effective_settings);
                    } catch (ImportValidationException) {
                        throw new NormalizationException;
                    }

                    return new MappingAttestation(
                        $pin, $contract->id, $contract->contract_version, $validation->mapping_version_id,
                        $mapping['bindings']['external_id'], $actor->id, CarbonImmutable::parse((string) DB::scalar('SELECT clock_timestamp()::text')),
                    );
                });
        } catch (QueryException $failure) {
            throw NormalizationStorageException::fromDatabase($failure);
        }
    }
}
