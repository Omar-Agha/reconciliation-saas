<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Validation\FinancialEvaluators;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-import-type Diagnostic from \App\Modules\Ingestion\Validation\FinancialRowEvaluator
 *
 * @phpstan-type MappedSample array{fields:list<string>,rows:list<array{position:int,values:array<string,mixed>,missing:list<string>,issues:list<Diagnostic>,errors:int,warnings:int}>}
 */
final readonly class ImportPreviewQuery
{
    public function __construct(private ImportBatchQuery $batches, private FinancialEvaluators $evaluators) {}

    /** @return Paginator<int,ImportRow> */
    public function source(User $actor, int $batchId): Paginator
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);
        abort_if($batch->published_revision === null, 404);

        return ImportRow::query()->published($batch->organization_id, $batch->id)
            ->orderBy('source_position')->simplePaginate(10, pageName: 'rows');
    }

    /** @return MappedSample */
    public function mapped(User $actor, int $batchId, array $configuration): array
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);
        Gate::forUser($actor)->authorize('validateImport', $batch);
        abort_if($batch->published_revision === null, 404);
        $mapping = ColumnMapping::make($configuration, $batch);
        $settings = $mapping->effectiveSettings($batch->dataSource()->firstOrFail(), $batch, []);
        $evaluator = $this->evaluators->resolve($this->evaluators->currentVersion(), $mapping->bindings, $settings);

        $rows = ImportRow::query()->published($batch->organization_id, $batch->id)->orderBy('source_position')->limit(5)->get()
            ->map(static function (ImportRow $row) use ($evaluator, $mapping): array {
                $missing = array_keys(array_diff($mapping->bindings, array_column($row->cells, 'column')));

                return ['position' => $row->source_position, 'missing' => $missing] + $evaluator->interpret($row->cells);
            })->all();

        return ['fields' => array_keys($mapping->bindings), 'rows' => $rows];
    }
}
