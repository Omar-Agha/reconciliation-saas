<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Enums\ValidationDiagnostic;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Models\ImportValidationError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-type DiagnosticRow array{source_position:int,issues:list<array{code:string,severity:string,field:?string,column:?int,message:string}>}
 */
final readonly class ImportValidationQuery
{
    public function __construct(private ImportBatchQuery $batches) {}

    /** @return Paginator<int,ImportValidation> */
    public function history(User $actor, int $batchId): Paginator
    {
        return $this->batches->forActor($actor)->findOrFail($batchId)->validations()
            ->with('mappingVersion.template')->orderByDesc('revision')->simplePaginate(15, pageName: 'history');
    }

    /**
     * @param  list<int>  $previewRowIds
     * @return array{validation:int,errors:int,affectedRows:int,truncated:bool,batchCode:?string,sample:list<DiagnosticRow>,preview:array<int,DiagnosticRow>}|null
     */
    public function blocking(User $actor, int $batchId, array $previewRowIds): ?array
    {
        $batch = $this->batches->forActor($actor)->with('currentValidation')->findOrFail($batchId);
        $validation = $batch->currentBlockingValidation();
        if ($validation === null || $validation->summary === null) {
            return null;
        }

        $filters = ['severity' => 'error'];
        $query = $this->rows($validation)->whereJsonContains('issues', [$filters]);
        $sample = (clone $query)->limit(5)->get()->map(fn (ImportValidationError $error): array => $this->present($error, $filters));
        $preview = [];
        if ($previewRowIds !== []) {
            Gate::forUser($actor)->authorize('download', $batch);
            $preview = $query->whereIn('import_validation_errors.import_row_id', array_slice($previewRowIds, 0, 10))
                ->get()->mapWithKeys(fn (ImportValidationError $error): array => [$error->import_row_id => $this->present($error, $filters)])->all();
        }

        return [
            'validation' => $validation->id,
            'errors' => $validation->summary['blocking_errors'],
            'affectedRows' => $validation->summary['invalid'],
            'truncated' => $validation->summary['details_truncated'],
            'batchCode' => $validation->summary['batch_code'],
            'sample' => $sample->all(),
            'preview' => $preview,
        ];
    }

    /** @return Paginator<int,DiagnosticRow> */
    public function diagnostics(User $actor, int $batchId, int $validationId, array $filters = [], ?int $position = null): Paginator
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        $validation = $batch->validations()->whereIn('status', [ValidationStatus::Passed->value, ValidationStatus::Invalid->value])->findOrFail($validationId);

        return $this->rows($validation)
            ->when($position !== null, fn (Builder $query) => $query->where('import_rows.source_position', $position))
            ->when($filters !== [], fn (Builder $query) => $query->whereJsonContains('issues', [$filters]))
            ->simplePaginate(25, pageName: 'diagnostics')
            ->through(fn (ImportValidationError $error): array => $this->present($error, $filters));
    }

    /** @return Builder<ImportValidationError> */
    private function rows(ImportValidation $validation): Builder
    {
        return ImportValidationError::query()
            ->where('import_validation_errors.organization_id', $validation->organization_id)
            ->where('import_validation_errors.import_batch_id', $validation->import_batch_id)
            ->where('import_validation_errors.parsing_revision', $validation->parsing_revision)
            ->where('import_validation_errors.import_validation_id', $validation->id)
            ->join('import_rows', fn (JoinClause $join) => $join
                ->on('import_rows.organization_id', 'import_validation_errors.organization_id')
                ->on('import_rows.import_batch_id', 'import_validation_errors.import_batch_id')
                ->on('import_rows.processing_revision', 'import_validation_errors.parsing_revision')
                ->on('import_rows.id', 'import_validation_errors.import_row_id'))
            ->select('import_validation_errors.import_row_id', 'import_validation_errors.issues', 'import_rows.source_position')
            ->orderBy('import_rows.source_position');
    }

    /** @return DiagnosticRow */
    private function present(ImportValidationError $error, array $filters): array
    {
        $issues = array_filter($error->issues, static fn (array $issue): bool => count(array_intersect_assoc($issue, $filters)) === count($filters));

        return [
            'source_position' => $error->source_position,
            'issues' => array_values(array_map(static fn (array $issue): array => $issue + [
                'message' => ValidationDiagnostic::from($issue['code'])->message(),
            ], $issues)),
        ];
    }
}
