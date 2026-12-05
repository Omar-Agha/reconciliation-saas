<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\ImportValidationException;

/** Verifies the pinned Prepared input without creating an execution or attestation. */
final readonly class ConfirmedNormalizationInput
{
    public function __construct(private FinancialEvaluators $evaluators) {}

    /** @return array{PreparedPin, int, ?int} */
    public function forBatch(ImportBatch $batch, int $validationId): array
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

        $stablePosition = $validation->validator_version === 1
            && ($validation->effective_settings['stable_external_id'] ?? null) === true
            && ($mapping['settings']['stable_external_id'] ?? null) === true
            ? ($mapping['bindings']['external_id'] ?? null)
            : null;

        return [new PreparedPin(
            $batch->organization_id, $batch->data_source_id, $batch->id, $validation->id, $revision, $validation->validator_version,
        ), $count, $stablePosition];
    }
}
