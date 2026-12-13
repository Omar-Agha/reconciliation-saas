<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Normalization\ConfirmedNormalizationInput;
use App\Modules\Transactions\Normalization\NormalizationException;
use Illuminate\Support\Facades\Gate;

final readonly class ImportReadiness
{
    public function __construct(private CustomerSourceIdentity $sources, private ConfirmedNormalizationInput $input) {}

    /** @return array{source:SourceIdentityDetails, bindings:array<string,int>, normalization:list<string>, automatic:list<string>, limitations:bool} */
    public function assess(User $actor, ImportBatch $batch, ImportValidation $validation, ?ImportParsePublication $publication): array
    {
        Gate::forUser($actor)->authorize('view', $batch);
        abort_unless($validation->organization_id === $batch->organization_id && $validation->import_batch_id === $batch->id
            && $validation->data_source_id === $batch->data_source_id, 404);

        $source = $this->sources->find($actor, $batch->data_source_id);
        $bindings = $validation->inline_mapping['bindings'] ?? $validation->mappingVersion?->configuration['bindings'] ?? [];
        $normalization = [];
        $automatic = [];
        if ($source->mode === null) {
            $normalization[] = 'readiness_identity_missing';
        }
        if ($source->archived) {
            $normalization[] = 'readiness_source_archived';
        }
        if ($source->mode === TransactionIdentityMode::StableExternal && ! isset($bindings['external_id'])) {
            $normalization[] = 'normalization_external_id_needed';
        }
        if ($validation->status === ValidationStatus::Passed && $publication !== null) {
            try {
                $mapping = $this->input->validatedMapping($batch, $validation, $publication);
                if ($source->mode === TransactionIdentityMode::StableExternal && isset($bindings['external_id'])
                    && ConfirmedNormalizationInput::stablePosition($validation, $mapping) === null) {
                    $normalization[] = 'normalization_assertion_needed';
                }
            } catch (NormalizationException) {
                $normalization[] = 'readiness_input_unavailable';
            }
        } else {
            $normalization[] = 'readiness_validation_required';
        }
        if (! isset($bindings['reference'])) {
            $automatic[] = 'readiness_reference_missing';
        }
        if ($source->mode === TransactionIdentityMode::RowOnly) {
            $automatic[] = 'readiness_row_matching';
        } elseif ($normalization !== []) {
            $automatic[] = 'readiness_normalization_required';
        }

        return ['source' => $source, 'bindings' => $bindings, 'normalization' => $normalization, 'automatic' => $automatic,
            'limitations' => $normalization !== [] || $automatic !== [] || ($validation->summary['warnings'] ?? 0) > 0];
    }
}
