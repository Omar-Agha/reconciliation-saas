<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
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
 * @property EvidenceFailure|ParsingFailure|null $failure_code
 * @property int|null $parser_version
 * @property array<string, mixed>|null $parser_config
 * @property array<string, mixed>|null $parser_metadata
 * @property int|null $published_revision
 * @property CarbonImmutable|null $parse_due_at
 * @property CarbonImmutable|null $parse_lease_until
 * @property string|null $parse_attempt_token
 * @property int $parse_attempts
 */
final class ImportBatch extends Model
{
    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory;

    protected $hidden = ['storage_disk', 'object_key', 'file_sha256', 'parser_config', 'parser_metadata', 'parse_attempt_token'];

    protected static function newFactory(): ImportBatchFactory
    {
        return ImportBatchFactory::new();
    }

    protected function casts(): array
    {
        return [
            'file_format' => ImportFileFormat::class,
            'status' => ImportBatchStatus::class,
            'uploaded_at' => 'immutable_datetime',
            'file_size' => 'integer',
            'processing_revision' => 'integer',
            'evidence_check_due_at' => 'immutable_datetime',
            'evidence_verified_at' => 'immutable_datetime',
            'parser_version' => 'integer',
            'parser_config' => 'array',
            'parser_metadata' => 'array',
            'published_revision' => 'integer',
            'parse_due_at' => 'immutable_datetime',
            'parse_lease_until' => 'immutable_datetime',
            'parse_attempts' => 'integer',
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

    /** @return Attribute<EvidenceFailure|ParsingFailure|null, EvidenceFailure|ParsingFailure|null> */
    protected function failureCode(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): EvidenceFailure|ParsingFailure|null => $value === null
                ? null : (EvidenceFailure::tryFrom($value) ?? ParsingFailure::from($value)),
            set: static fn (EvidenceFailure|ParsingFailure|null $value): ?string => $value?->value,
        );
    }

    public function scheduleParsing(): void
    {
        $this->status = ImportBatchStatus::Parsing;
        $this->evidence_check_due_at = null;
        $this->parse_due_at = now()->toImmutable();
        $this->parse_attempts = 0;
    }

    public function clearParsingLease(): void
    {
        $this->parse_due_at = null;
        $this->parse_attempt_token = null;
        $this->parse_lease_until = null;
    }

    public function awaitsEvidenceCheck(int $revision): bool
    {
        return $this->status === ImportBatchStatus::Uploaded
            && $this->processing_revision === $revision
            && $this->evidence_check_due_at !== null;
    }
}
