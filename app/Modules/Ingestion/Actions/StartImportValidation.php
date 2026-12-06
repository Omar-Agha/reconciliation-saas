<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Models\MappingTemplate;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Tenancy\Enums\OrganizationPermission;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Tenancy\OrganizationAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class StartImportValidation
{
    public function __construct(private OrganizationAccess $access, private RecordAuditEvent $audit, private FinancialEvaluators $evaluators) {}

    /** @param array<string,mixed>|null $inlineMapping @param array<string,mixed> $overrides */
    public function execute(User $actor, int $batchId, string $requestKey, ?int $mappingVersionId = null, ?array $inlineMapping = null, array $overrides = []): ImportValidation
    {
        return $this->access->mutate($actor, OrganizationPermission::ImportFinancialRecords, function (Organization $organization) use ($actor, $batchId, $requestKey, $mappingVersionId, $inlineMapping, $overrides): ImportValidation {
            $query = ImportBatch::query()->where('organization_id', $organization->id);
            $observed = (clone $query)->findOrFail($batchId);
            $source = DataSource::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($observed->data_source_id);
            $batch = $query->lockForUpdate()->findOrFail($batchId);
            Gate::forUser($actor)->authorize('validateImport', $batch);
            if ($batch->reprocess_request_id !== null) {
                throw ValidationException::withMessages(['batch' => __('Resolve reprocessing before validating this import.')]);
            }

            if (! Str::isUuid($requestKey) || ($mappingVersionId === null) === ($inlineMapping === null)) {
                throw ValidationException::withMessages(['mapping' => __('Provide a request ID and exactly one saved version or inline mapping.')]);
            }
            ColumnMapping::checkOverrides($overrides);
            ksort($overrides);
            $inline = $inlineMapping === null ? null : ColumnMapping::make($inlineMapping, $batch)->snapshot();
            $hash = hash('sha256', json_encode([$mappingVersionId, $inline, $overrides], JSON_THROW_ON_ERROR));
            $saved = $batch->validations()->where('request_key', $requestKey)->first();
            if ($saved !== null) {
                if ($saved->parsing_revision !== $batch->published_revision || $batch->current_validation_id === null) {
                    throw ValidationException::withMessages(['batch' => __('Submit a fresh validation for the current publication.')]);
                }
                if ($saved->request_hash !== $hash) {
                    throw ValidationException::withMessages(['mapping' => __('This request ID was already used with different mapping settings.')]);
                }

                return $saved;
            }

            $publication = $batch->currentPublication();
            if (! in_array($batch->status, [ImportBatchStatus::AwaitingMapping, ImportBatchStatus::Ready], true)
                || $publication === null) {
                throw ValidationException::withMessages(['batch' => __('Select an unprepared batch with published source rows and no active validation.')]);
            }
            $configuration = $inline ?? $this->savedMapping($batch, $mappingVersionId);
            $effective = ColumnMapping::make($configuration, $batch)->effectiveSettings($source, $batch, $overrides);

            $validation = new ImportValidation;
            $validation->organization_id = $organization->id;
            $validation->data_source_id = $source->id;
            $validation->import_batch_id = $batch->id;
            $validation->revision = $batch->processing_revision + 1;
            $validation->parsing_revision = $publication->parsing_revision;
            $validation->mapping_version_id = $mappingVersionId;
            $validation->inline_mapping = $inline;
            $validation->effective_settings = $effective;
            $validation->validator_version = $this->evaluators->currentVersion();
            $validation->request_key = $requestKey;
            $validation->request_hash = $hash;
            $validation->status = ValidationStatus::Pending;
            $validation->created_by_user_id = $actor->id;
            $validation->created_at = now()->toImmutable();
            $validation->save();

            $batch->scheduleValidation($validation);
            $batch->save();
            $this->audit->execute(AuditAction::ImportValidationStarted, $validation, $actor, $organization, [
                'revision' => $validation->revision,
                'validator_version' => $validation->validator_version,
            ]);

            return $validation;
        });
    }

    /** @return array<string,mixed> */
    private function savedMapping(ImportBatch $batch, ?int $mappingVersionId): array
    {
        $scope = ['organization_id' => $batch->organization_id, 'data_source_id' => $batch->data_source_id];
        $version = MappingVersion::query()->where($scope)->findOrFail($mappingVersionId);
        $template = MappingTemplate::query()->where($scope)->findOrFail($version->mapping_template_id);
        if ($template->archived_at !== null) {
            throw ValidationException::withMessages(['mapping' => __('Select an active mapping template.')]);
        }
        if ($version->mapping_contract_version !== ColumnMapping::VERSION || $version->structure_signature !== ColumnMapping::structureSignature($batch)) {
            throw ValidationException::withMessages(['mapping' => __('The file structure differs from this mapping version. Review the column positions and submit a new version or inline mapping.')]);
        }

        return $version->configuration;
    }
}
