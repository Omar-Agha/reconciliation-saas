<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Enums\ValidationDiagnostic;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Models\ImportValidationError;
use Illuminate\Pagination\Paginator;

final readonly class ImportValidationQuery
{
    public function __construct(private ImportBatchQuery $batches) {}

    /** @return Paginator<int,ImportValidation> */
    public function history(User $actor, int $batchId): Paginator
    {
        return $this->batches->forActor($actor)->findOrFail($batchId)->validations()
            ->with('mappingVersion.template')->orderByDesc('revision')->simplePaginate(15, pageName: 'history');
    }

    /** @return Paginator<int,array{source_position:int,issues:list<array{code:string,severity:string,field:?string,column:?int,message:string}>}> */
    public function diagnostics(User $actor, int $batchId, int $validationId, array $filters = []): Paginator
    {
        $batch = $this->batches->forActor($actor)->findOrFail($batchId);
        $validation = $batch->validations()->whereIn('status', [ValidationStatus::Passed->value, ValidationStatus::Invalid->value])->findOrFail($validationId);

        return ImportValidationError::query()->where('import_validation_errors.organization_id', $batch->organization_id)
            ->where('import_validation_errors.import_batch_id', $batch->id)->where('import_validation_id', $validation->id)
            ->when($filters !== [], fn ($query) => $query->whereJsonContains('issues', [$filters]))
            ->join('import_rows', 'import_rows.id', '=', 'import_validation_errors.import_row_id')->orderBy('import_rows.source_position')
            ->simplePaginate(25, ['import_validation_errors.*', 'import_rows.source_position'], 'diagnostics')
            ->through(static fn (ImportValidationError $error): array => [
                'source_position' => $error->source_position,
                'issues' => array_map(static fn (array $issue): array => [
                    'code' => $issue['code'], 'severity' => $issue['severity'], 'field' => $issue['field'],
                    'column' => $issue['column'], 'message' => ValidationDiagnostic::from($issue['code'])->message(),
                ], array_values(array_filter($error->issues, static fn (array $issue): bool => count(array_intersect_assoc($issue, $filters)) === count($filters)))),
            ]);
    }
}
