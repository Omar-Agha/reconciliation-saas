<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $import_batch_id
 * @property int $processing_revision
 * @property int $source_position
 * @property list<array{column:int,type:string,value:string|null,style?:int}> $cells
 */
final class ImportRow extends Model
{
    public $timestamps = false;

    protected $hidden = ['cells'];

    protected function casts(): array
    {
        return ['cells' => 'array'];
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    /** @param Builder<self> $query */
    public function scopeStaged(Builder $query, ImportBatch $batch): void
    {
        $query->where('organization_id', $batch->organization_id)->where('import_batch_id', $batch->id)
            ->where('processing_revision', $batch->processing_revision)
            ->whereNotExists(fn (QueryBuilder $publication) => $publication->selectRaw('1')->from('import_parse_publications')
                ->where('organization_id', $batch->organization_id)->where('data_source_id', $batch->data_source_id)
                ->where('import_batch_id', $batch->id)->where('parsing_revision', $batch->processing_revision));
    }

    /** @param Builder<self> $query */
    public function scopePublished(Builder $query, int $organizationId, int $batchId): void
    {
        $query->where('organization_id', $organizationId)->where('import_batch_id', $batchId)
            ->whereExists(function (QueryBuilder $batch): void {
                $batch->selectRaw('1')->from('import_batches')
                    ->whereColumn('import_batches.organization_id', 'import_rows.organization_id')
                    ->whereColumn('import_batches.id', 'import_rows.import_batch_id')
                    ->whereColumn('import_batches.published_revision', 'import_rows.processing_revision');
            });
    }
}
