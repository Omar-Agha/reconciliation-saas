<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Mapping\ColumnMapping;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Validation\FinancialRowValidator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;

final readonly class ImportPreviewQuery
{
    public function __construct(private ImportBatchQuery $batches) {}

    /** @return Paginator<int,ImportRow> */
    public function source(User $actor, int $batchId): Paginator
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);
        abort_if($batch->published_revision === null, 404);

        return ImportRow::query()->published($batch->organization_id, $batch->id)
            ->orderBy('source_position')->simplePaginate(10, pageName: 'rows');
    }

    /** @return list<array{position:int,values:array<string,mixed>,errors:int,warnings:int}> */
    public function mapped(User $actor, int $batchId, array $configuration): array
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        Gate::forUser($actor)->authorize('download', $batch);
        Gate::forUser($actor)->authorize('validateImport', $batch);
        abort_if($batch->published_revision === null, 404);
        $mapping = ColumnMapping::make($configuration, $batch);
        $evaluator = new FinancialRowValidator($mapping->bindings, $mapping->effectiveSettings($batch->dataSource()->firstOrFail(), $batch, []));

        return ImportRow::query()->published($batch->organization_id, $batch->id)->orderBy('source_position')->limit(5)->get()
            ->map(static function (ImportRow $row) use ($evaluator): array {
                $result = $evaluator->interpret($row->cells);

                return ['position' => $row->source_position, 'values' => $result['values'], 'errors' => $result['errors'], 'warnings' => $result['warnings']];
            })->all();
    }
}
