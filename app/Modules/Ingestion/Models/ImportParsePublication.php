<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $import_batch_id
 * @property int $parsing_revision
 * @property int $parser_version
 * @property array<string, mixed> $parser_config
 * @property array<string, mixed> $parser_metadata
 * @property array<string, mixed> $header_evidence
 * @property int $record_count
 * @property string $file_sha256
 * @property int $file_size
 * @property CarbonImmutable|null $evidence_verified_at
 * @property CarbonImmutable|null $published_at
 * @property int|null $actor_user_id
 * @property string|null $actor_label
 */
final class ImportParsePublication extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $hidden = ['file_sha256', 'parser_config', 'parser_metadata', 'header_evidence', 'actor_user_id', 'actor_label'];

    protected function casts(): array
    {
        return [
            'parser_config' => 'array',
            'parser_metadata' => 'array',
            'header_evidence' => 'array',
            'evidence_verified_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }

    /** @param Builder<self> $query */
    public function scopeForRevision(Builder $query, int $organizationId, int $sourceId, int $batchId, int $revision): void
    {
        $query->where([
            'organization_id' => $organizationId,
            'data_source_id' => $sourceId,
            'import_batch_id' => $batchId,
            'parsing_revision' => $revision,
        ]);
    }

    /** @return Builder<ImportRow> */
    public function rows(): Builder
    {
        return ImportRow::query()->where([
            'organization_id' => $this->organization_id,
            'import_batch_id' => $this->import_batch_id,
            'processing_revision' => $this->parsing_revision,
        ]);
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return $this->parser_metadata + ['header' => $this->header_evidence, 'record_count' => $this->record_count];
    }
}
