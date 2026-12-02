<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $uploaded_by_user_id
 * @property string $original_filename
 * @property ImportFileFormat $file_format
 * @property int $file_size
 * @property string $file_sha256
 * @property string $storage_disk
 * @property string $object_key
 * @property ImportBatchStatus $status
 * @property int $processing_revision
 * @property CarbonImmutable|null $evidence_check_due_at
 * @property CarbonImmutable|null $evidence_verified_at
 * @property EvidenceFailure|null $failure_code
 */
final class ImportBatch extends Model
{
    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory;

    protected $hidden = ['storage_disk', 'object_key', 'file_sha256'];

    protected static function newFactory(): ImportBatchFactory
    {
        return ImportBatchFactory::new();
    }

    protected function casts(): array
    {
        return [
            'file_format' => ImportFileFormat::class,
            'status' => ImportBatchStatus::class,
            'failure_code' => EvidenceFailure::class,
            'uploaded_at' => 'immutable_datetime',
            'file_size' => 'integer',
            'processing_revision' => 'integer',
            'evidence_check_due_at' => 'immutable_datetime',
            'evidence_verified_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<DataSource, $this> */
    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function awaitsEvidenceCheck(int $revision): bool
    {
        return $this->status === ImportBatchStatus::Uploaded
            && $this->processing_revision === $revision
            && $this->evidence_check_due_at !== null;
    }
}
