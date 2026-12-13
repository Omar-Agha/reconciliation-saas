<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\ImportValidationException;

/** Verifies the pinned Prepared input without creating an execution or attestation. */
final readonly class ConfirmedNormalizationInput
{
    public function __construct(private FinancialEvaluators $evaluators) {}

    /** @return array{PreparedPin, int, ?int} */
    public function forBatch(ImportBatch $batch, int $validationId): array
    {
        if ($batch->status !== ImportBatchStatus::Prepared || $batch->current_validation_id !== $validationId
            || $batch->confirmed_at === null || $batch->confirmed_by_user_id === null) {
            throw new NormalizationException;
        }

        $validation = $batch->validations()->where('data_source_id', $batch->data_source_id)->find($validationId);
        if ($validation === null) {
            throw new NormalizationException;
        }

        $publication = $validation->publication();
        $mapping = $this->validatedMapping($batch, $validation, $publication);

        return [new PreparedPin(
            $batch->organization_id, $batch->data_source_id, $batch->id, $validation->id, $publication->parsing_revision, $validation->validator_version,
        ), $publication->record_count, self::stablePosition($validation, $mapping)];
    }

    /** @return array{bindings:array<string,int>,settings:array<string,mixed>} */
    public function validatedMapping(ImportBatch $batch, ImportValidation $validation, ImportParsePublication $publication): array
    {
        if ($validation->id !== $batch->current_validation_id || $validation->status !== ValidationStatus::Passed
            || $validation->parsing_revision !== $batch->published_revision || $validation->revision !== $batch->processing_revision
            || ($validation->summary['invalid'] ?? null) !== 0 || ($validation->summary['blocking_errors'] ?? null) !== 0) {
            throw new NormalizationException;
        }

        $count = $publication->record_count;
        if ($publication->evidence_verified_at === null || $count < 1 || $count > 99999
            || ($validation->summary['valid'] ?? null) !== $count || ($validation->summary['inspected'] ?? null) !== $count) {
            throw new NormalizationException;
        }

        try {
            $mapping = $this->evaluators->pinnedMapping($validation);
            $this->evaluators->resolve($validation->validator_version, $mapping['bindings'], $validation->effective_settings);

            return $mapping;
        } catch (ImportValidationException) {
            throw new NormalizationException;
        }
    }

    /** @param array{bindings:array<string,int>,settings:array<string,mixed>} $mapping */
    public static function stablePosition(ImportValidation $validation, array $mapping): ?int
    {
        return $validation->validator_version === 1
            && ($validation->effective_settings['stable_external_id'] ?? null) === true
            && ($mapping['settings']['stable_external_id'] ?? null) === true
            ? ($mapping['bindings']['external_id'] ?? null)
            : null;
    }
}
