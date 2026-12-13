<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Ingestion\Validation\FinancialRowEvaluator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-import-type Diagnostic from \App\Modules\Ingestion\Validation\FinancialRowEvaluator
 *
 * @phpstan-type MappedSample array{fields:list<string>,rows:list<array{position:int,values:array<string,mixed>,missing:list<string>,issues:list<Diagnostic>,errors:int,warnings:int}>}
 */
final readonly class ImportPreviewQuery
{
    public function __construct(private ImportBatchQuery $batches, private FinancialEvaluators $evaluators, private ImportPublicationQuery $publications) {}

    /** @return Paginator<int,ImportRow> */
    public function source(User $actor, int $batchId, ?int $validationId = null, ?int $position = null, ?int $publicationRevision = null): Paginator
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);
        abort_if($validationId !== null && $publicationRevision !== null, 404);
        $publication = match (true) {
            $validationId !== null => $batch->validations()->findOrFail($validationId)->publication(),
            $publicationRevision !== null => $this->publications->evidence($actor, $batch, $publicationRevision),
            default => $batch->currentPublication(),
        };
        abort_if($publication === null, 404);

        return $this->publications->rows($actor, $batch, $publication, $position);
    }

    /** @return MappedSample */
    public function mapped(User $actor, int $batchId, array $configuration): array
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);
        Gate::forUser($actor)->authorize('validateImport', $batch);
        abort_if($batch->reprocess_request_id !== null, 409);
        $publication = $batch->currentPublication();
        abort_if($publication === null, 404);
        $mapping = ColumnMapping::make($configuration, $batch);
        $settings = $mapping->effectiveSettings($batch->dataSource()->firstOrFail(), $batch, []);
        $evaluator = $this->evaluators->resolve($this->evaluators->currentVersion(), $mapping->bindings, $settings);

        return $this->sample($publication, $mapping->bindings, $evaluator);
    }

    /** @return MappedSample */
    public function validated(User $actor, int $batchId, int $validationId): array
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);
        Gate::forUser($actor)->authorize('confirmImport', $batch);
        $validation = $batch->validations()->findOrFail($validationId);
        $mapping = $this->evaluators->pinnedMapping($validation);
        $evaluator = $this->evaluators->resolve($validation->validator_version, $mapping['bindings'], $validation->effective_settings);

        return $this->sample($validation->publication(), $mapping['bindings'], $evaluator);
    }

    /** @param array<string,int> $bindings @return MappedSample */
    private function sample(ImportParsePublication $publication, array $bindings, FinancialRowEvaluator $evaluator): array
    {
        $rows = $publication->rows()->orderBy('source_position')->limit(5)->get()
            ->map(static function (ImportRow $row) use ($evaluator, $bindings): array {
                $missing = array_keys(array_diff($bindings, array_column($row->cells, 'column')));

                return ['position' => $row->source_position, 'missing' => $missing] + $evaluator->interpret($row->cells);
            })->all();

        return ['fields' => array_keys($bindings), 'rows' => $rows];
    }
}
