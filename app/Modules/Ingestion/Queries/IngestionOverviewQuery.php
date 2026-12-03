<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Queries;

use App\Models\User;
use App\Modules\DataSources\Queries\DataSourceQuery;
use Illuminate\Support\Collection;

final readonly class IngestionOverviewQuery
{
    public function __construct(private ImportBatchQuery $batches, private MappingTemplateQuery $templates, private DataSourceQuery $sources) {}

    /** @return array{sources:int,total:int,attention:int,processing:int,prepared:int,templates:int,last_upload:?string,recent:Collection} */
    public function forActor(User $actor, ?int $sourceId = null): array
    {
        $sources = $this->sources->forActor($actor);
        if ($sourceId !== null) {
            (clone $sources)->findOrFail($sourceId);
        }
        $batches = $this->batches->forActor($actor)->when($sourceId !== null, fn ($query) => $query->where('data_source_id', $sourceId));
        $counts = (clone $batches)->selectRaw("
            count(*) AS total,
            count(*) FILTER (WHERE status IN ('uploaded', 'failed', 'awaiting_mapping', 'ready')) AS attention,
            count(*) FILTER (WHERE status IN ('parsing', 'validating')) AS processing,
            count(*) FILTER (WHERE status = 'prepared') AS prepared,
            max(uploaded_at)::text AS last_upload
        ")->toBase()->first();

        return [
            'sources' => $sourceId === null ? $sources->whereNull('archived_at')->count() : 0,
            'total' => (int) $counts->total,
            'attention' => (int) $counts->attention,
            'processing' => (int) $counts->processing,
            'prepared' => (int) $counts->prepared,
            'templates' => $this->templates->forActor($actor)->whereNull('archived_at')
                ->when($sourceId !== null, fn ($query) => $query->where('data_source_id', $sourceId))->count(),
            'last_upload' => $counts->last_upload,
            'recent' => $batches->with('dataSource:id,name')->latest('uploaded_at')->orderByDesc('id')->limit(5)->get(),
        ];
    }
}
