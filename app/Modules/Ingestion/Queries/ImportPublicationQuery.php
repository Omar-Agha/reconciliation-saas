<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
use App\Modules\Ingestion\Models\ImportRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;

final readonly class ImportPublicationQuery
{
    /** @return Paginator<int,ImportParsePublication> */
    public function history(User $actor, ImportBatch $batch): Paginator
    {
        Gate::forUser($actor)->authorize('view', $batch);

        return $this->scope($batch)->orderByDesc('parsing_revision')->simplePaginate(10, pageName: 'publications');
    }

    public function previous(User $actor, ImportBatch $batch): ?ImportParsePublication
    {
        Gate::forUser($actor)->authorize('view', $batch);

        return $this->scope($batch)->where('parsing_revision', '<', $batch->published_revision)
            ->orderByDesc('parsing_revision')->first();
    }

    public function evidence(User $actor, ImportBatch $batch, int $revision): ImportParsePublication
    {
        Gate::forUser($actor)->authorize('download', $batch);

        return $this->scope($batch)->where('parsing_revision', $revision)->firstOrFail();
    }

    /** @return Paginator<int,ImportRow> */
    public function rows(User $actor, ImportBatch $batch, ImportParsePublication $publication, ?int $position = null): Paginator
    {
        Gate::forUser($actor)->authorize('download', $batch);
        abort_unless($publication->organization_id === $batch->organization_id && $publication->data_source_id === $batch->data_source_id
            && $publication->import_batch_id === $batch->id, 404);

        return $publication->rows()->when($position !== null, fn ($rows) => $rows->where('source_position', $position))
            ->orderBy('source_position')->simplePaginate(10, pageName: 'rows');
    }

    /** @return Builder<ImportParsePublication> */
    private function scope(ImportBatch $batch): Builder
    {
        return ImportParsePublication::query()->where([
            'organization_id' => $batch->organization_id, 'data_source_id' => $batch->data_source_id,
            'import_batch_id' => $batch->id,
        ]);
    }
}
