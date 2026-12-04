<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\FinancialRowEvaluator;
use App\Modules\Ingestion\Validation\ImportValidationException;
use App\Modules\Transactions\Normalization\NormalizationAuthority;
use App\Modules\Transactions\Normalization\NormalizationClaim;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\PreparedRow as NormalizationRow;
use Carbon\CarbonImmutable;
use ErrorException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use TypeError;
use ValueError;

/**
 * @phpstan-import-type Diagnostic from FinancialRowEvaluator
 *
 * @phpstan-type PreparedEvidence array{
 *     organization_id:int, data_source_id:int, import_batch_id:int,
 *     original:array{format:string, filename:string, byte_count:int, sha256:string, verified_at:CarbonImmutable},
 *     parser_version:int, parsing_revision:int, validation_id:int, validation_revision:int, validator_version:int,
 *     mapping_version_id:?int, mapping:array{bindings:array<string,int>,settings:array<string,mixed>}, effective_settings:array<string,mixed>,
 *     confirmed_by_user_id:int, confirmed_at:CarbonImmutable, row_count:int
 * }
 * @phpstan-type PreparedRow array{id:int, source_position:int, values:array<string,mixed>, issues:list<Diagnostic>}
 */
final readonly class PreparedImportQuery
{
    private const WORKER_PAGE_SIZE = 32;

    public function __construct(
        private ImportBatchQuery $batches,
        private FinancialEvaluators $evaluators,
        private NormalizationAuthority $normalization,
    ) {}

    /** @return array{evidence:PreparedEvidence, rows:list<PreparedRow>, next_position:?int} */
    public function page(User $actor, int $batchId, int $afterPosition = 0, int $limit = 64): array
    {
        if ($afterPosition < 0 || $limit < 1 || $limit > 128) {
            throw new InvalidArgumentException('The Prepared source cursor or page limit is invalid.');
        }

        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);

        [$validation, $recordCount] = $this->contract($batch);
        $mapping = $this->evaluators->pinnedMapping($validation);
        [$rows, $next] = $this->traverse($batch, $validation, $recordCount, $afterPosition, $limit, $mapping);

        return [
            'evidence' => [
                'organization_id' => $batch->organization_id, 'data_source_id' => $batch->data_source_id, 'import_batch_id' => $batch->id,
                'original' => ['format' => $batch->file_format->value, 'filename' => $batch->original_filename, 'byte_count' => $batch->file_size,
                    'sha256' => $batch->file_sha256, 'verified_at' => $batch->evidence_verified_at],
                'parser_version' => $batch->parser_version, 'parsing_revision' => $batch->published_revision,
                'validation_id' => $validation->id, 'validation_revision' => $validation->revision, 'validator_version' => $validation->validator_version,
                'mapping_version_id' => $validation->mapping_version_id, 'mapping' => $mapping, 'effective_settings' => $validation->effective_settings,
                'confirmed_by_user_id' => $batch->confirmed_by_user_id, 'confirmed_at' => $batch->confirmed_at, 'row_count' => $recordCount,
            ],
            'rows' => $rows,
            'next_position' => $next,
        ];
    }

    /** @internal The cursor and scope come exclusively from the live execution claim. */
    public function normalizationPage(NormalizationClaim $claim): PreparedNormalizationPage
    {
        return $this->normalization->transaction(function () use ($claim): PreparedNormalizationPage {
            $count = $this->normalization->preparedRowCount($claim);
            $pin = $claim->pin;
            $batch = ImportBatch::query()->where('organization_id', $pin->organizationId)
                ->where('data_source_id', $pin->sourceId)->find($pin->batchId);

            try {
                if ($batch === null) {
                    throw new NormalizationException;
                }
                [$validation, $recordCount] = $this->contract($batch);
                $parserVersion = $batch->parser_version;
                if ($recordCount !== $count || $validation->id !== $pin->validationId
                    || $validation->parsing_revision !== $pin->parsingRevision
                    || $validation->validator_version !== $pin->evaluatorVersion || $parserVersion === null) {
                    throw new NormalizationException;
                }

                [$rows, $next] = $this->traverse(
                    $batch, $validation, $recordCount, $claim->cursor, self::WORKER_PAGE_SIZE,
                    $this->evaluators->pinnedMapping($validation),
                );
            } catch (ImportValidationException) {
                throw new NormalizationException;
            }

            $this->normalization->preparedRowCount($claim);

            return new PreparedNormalizationPage(
                array_map(static fn (array $row): NormalizationRow => new NormalizationRow(
                    $pin, $row['id'], $row['source_position'], $row['values'], $row['issues'],
                ), $rows),
                $next === null,
                $recordCount,
                $parserVersion,
                $validation->validator_version,
            );
        });
    }

    /** @return array{ImportValidation, int} */
    private function contract(ImportBatch $batch): array
    {
        $recordCount = $batch->parser_metadata['record_count'] ?? null;
        if ($batch->status !== ImportBatchStatus::Prepared || $batch->published_revision === null || $batch->parser_version === null
            || $batch->evidence_verified_at === null || $batch->confirmed_at === null || $batch->confirmed_by_user_id === null
            || ! is_int($recordCount) || $recordCount < 1) {
            throw new ImportValidationException(ValidationFailure::Contract);
        }

        $validation = $batch->validations()->where('data_source_id', $batch->data_source_id)->find($batch->current_validation_id);
        if ($validation === null || $validation->status !== ValidationStatus::Passed
            || $validation->parsing_revision !== $batch->published_revision || $validation->revision !== $batch->processing_revision
            || ($validation->summary['blocking_errors'] ?? null) !== 0 || ($validation->summary['invalid'] ?? null) !== 0
            || ($validation->summary['valid'] ?? null) !== $recordCount || ($validation->summary['inspected'] ?? null) !== $recordCount) {
            throw new ImportValidationException(ValidationFailure::Contract);
        }

        return [$validation, $recordCount];
    }

    /**
     * @param  array{bindings:array<string,int>,settings:array<string,mixed>}  $mapping
     * @return array{list<PreparedRow>, ?int}
     */
    private function traverse(ImportBatch $batch, ImportValidation $validation, int $recordCount, int $afterPosition, int $limit, array $mapping): array
    {
        $rows = [];
        try {
            $evaluator = $this->evaluators->resolve($validation->validator_version, $mapping['bindings'], $validation->effective_settings);
            $published = ImportRow::query()->published($batch->organization_id, $batch->id)
                ->where('processing_revision', $validation->parsing_revision);
            if ($afterPosition === 0 && $published->count() !== $recordCount) {
                throw new ImportValidationException(ValidationFailure::Contract);
            }
            $sourceRows = $published->where('source_position', '>', $afterPosition)->orderBy('source_position')
                ->limit($limit + 1)->get(['id', 'source_position', 'cells']);
            foreach ($sourceRows->take($limit) as $sourceRow) {
                // A Passed revision has already excluded every blocking identifier conflict.
                $result = $evaluator->interpret($sourceRow->cells);
                if ($result['errors'] !== 0 || ! isset($result['values']['transaction_date'], $result['values']['amount'], $result['values']['currency'])) {
                    throw new ImportValidationException(ValidationFailure::Contract);
                }
                $rows[] = ['id' => $sourceRow->id, 'source_position' => $sourceRow->source_position,
                    'values' => $result['values'], 'issues' => $result['issues']];
            }
        } catch (ErrorException|TypeError|ValueError) {
            throw new ImportValidationException(ValidationFailure::Contract);
        }

        return [$rows, $sourceRows->count() > $limit ? $rows[array_key_last($rows)]['source_position'] : null];
    }
}
