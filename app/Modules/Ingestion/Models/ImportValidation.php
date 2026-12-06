<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use App\Modules\Ingestion\Enums\ValidationStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $import_batch_id
 * @property int $revision
 * @property int $parsing_revision
 * @property int|null $mapping_version_id
 * @property array<string,mixed>|null $inline_mapping
 * @property array<string,mixed> $effective_settings
 * @property int $validator_version
 * @property string $request_key
 * @property string $request_hash
 * @property int $created_by_user_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property ValidationStatus $status
 * @property array{inspected:int,valid:int,invalid:int,blocking_errors:int,warnings:int,retained_rows:int,details_truncated:bool,batch_code:?string}|null $summary
 */
final class ImportValidation extends Model
{
    public $timestamps = false;

    protected $hidden = ['inline_mapping', 'effective_settings', 'request_key', 'request_hash'];

    public function publication(): ImportParsePublication
    {
        return ImportParsePublication::query()
            ->forRevision($this->organization_id, $this->data_source_id, $this->import_batch_id, $this->parsing_revision)->firstOrFail();
    }

    protected function casts(): array
    {
        return [
            'inline_mapping' => 'array',
            'effective_settings' => 'array',
            'summary' => 'array',
            'status' => ValidationStatus::class,
            'created_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MappingVersion,$this> */
    public function mappingVersion(): BelongsTo
    {
        return $this->belongsTo(MappingVersion::class);
    }
}
