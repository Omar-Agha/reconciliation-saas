<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Models;

use App\Models\User;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Enums\ReprocessingReason;
use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $data_source_id
 * @property int $uploaded_by_user_id
 * @property string $original_filename
 * @property ImportFileFormat $file_format
 * @property CarbonImmutable $uploaded_at
 * @property int $file_size
 * @property string $file_sha256
 * @property string $storage_disk
 * @property string $object_key
 * @property ImportBatchStatus $status
 * @property int $processing_revision
 * @property CarbonImmutable|null $evidence_check_due_at
 * @property CarbonImmutable|null $evidence_verified_at
 * @property EvidenceFailure|ParsingFailure|ValidationFailure|null $failure_code
 * @property int|null $parser_version
 * @property array<string, mixed>|null $parser_config
 * @property array<string, mixed>|null $parser_metadata
 * @property int|null $published_revision
 * @property CarbonImmutable|null $parse_due_at
 * @property CarbonImmutable|null $parse_lease_until
 * @property string|null $parse_attempt_token
 * @property int $parse_attempts
 * @property string|null $reprocess_request_id
 * @property int|null $reprocess_base_revision
 * @property int|null $reprocess_requested_revision
 * @property int|null $reprocess_revision
 * @property int|null $reprocess_parser_version
 * @property array<string, mixed>|null $reprocess_parser_config
 * @property int|null $reprocess_requested_by_user_id
 * @property CarbonImmutable|null $reprocess_requested_at
 * @property ReprocessingReason|null $reprocess_reason
 * @property int|null $current_validation_id
 * @property int|null $confirmed_by_user_id
 * @property CarbonImmutable|null $confirmed_at
 */
final class ImportBatch extends Model
{
    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory;

    protected $hidden = ['storage_disk', 'object_key', 'file_sha256', 'parser_config', 'parser_metadata', 'parse_attempt_token', 'reprocess_parser_config'];

    protected static function newFactory(): ImportBatchFactory
    {
        return ImportBatchFactory::new();
    }

    public function currentBlockingValidation(): ?ImportValidation
    {
        if ($this->status !== ImportBatchStatus::AwaitingMapping) {
            return null;
        }
        $validation = $this->currentValidation;
        if ($validation?->status !== ValidationStatus::Invalid || $validation->revision !== $this->processing_revision
            || $validation->parsing_revision !== $this->published_revision || ($validation->summary['blocking_errors'] ?? 0) === 0) {
            return null;
        }

        return $validation;
    }

    public function acceptsCorrectedUpload(): bool
    {
        return $this->status === ImportBatchStatus::Failed || $this->currentBlockingValidation() !== null;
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
            'confirmed_at' => 'immutable_datetime',
            'reprocess_parser_config' => 'array',
            'reprocess_requested_at' => 'immutable_datetime',
            'reprocess_reason' => ReprocessingReason::class,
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

    /** @return Attribute<EvidenceFailure|ParsingFailure|ValidationFailure|null, EvidenceFailure|ParsingFailure|ValidationFailure|null> */
    protected function failureCode(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): EvidenceFailure|ParsingFailure|ValidationFailure|null => $value === null
                ? null : (EvidenceFailure::tryFrom($value) ?? ParsingFailure::tryFrom($value) ?? ValidationFailure::from($value)),
            set: static fn (EvidenceFailure|ParsingFailure|ValidationFailure|null $value): ?string => $value?->value,
        );
    }

    public function scheduleParsing(): void
    {
        $this->status = ImportBatchStatus::Parsing;
        $this->evidence_check_due_at = null;
        $this->parse_due_at = now()->toImmutable();
        $this->parse_attempts = 0;
    }

    public function clearReprocessing(): void
    {
        $this->forceFill([
            'reprocess_request_id' => null, 'reprocess_base_revision' => null, 'reprocess_requested_revision' => null,
            'reprocess_revision' => null, 'reprocess_parser_version' => null, 'reprocess_parser_config' => null,
            'reprocess_requested_by_user_id' => null, 'reprocess_requested_at' => null, 'reprocess_reason' => null,
        ]);
    }

    /** @return array{request_id:?string,base_revision:?int,work_revision:?int} */
    public function reprocessingAudit(): array
    {
        return ['request_id' => $this->reprocess_request_id, 'base_revision' => $this->reprocess_base_revision, 'work_revision' => $this->reprocess_revision];
    }

    public function currentPublication(): ?ImportParsePublication
    {
        return $this->published_revision === null ? null : ImportParsePublication::query()
            ->forRevision($this->organization_id, $this->data_source_id, $this->id, $this->published_revision)->firstOrFail();
    }

    /** @return HasMany<ImportValidation, $this> */
    public function validations(): HasMany
    {
        return $this->hasMany(ImportValidation::class)->where('organization_id', $this->organization_id);
    }

    /** @return BelongsTo<ImportValidation,$this> */
    public function currentValidation(): BelongsTo
    {
        return $this->belongsTo(ImportValidation::class, 'current_validation_id');
    }

    /** @return BelongsTo<User,$this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function scheduleValidation(ImportValidation $validation): void
    {
        $this->current_validation_id = $validation->id;
        $this->processing_revision = $validation->revision;
        $this->clearParsingLease();
        $this->parse_due_at = now()->toImmutable();
        $this->parse_attempts = 0;
        $this->failure_code = null;
        $this->status = ImportBatchStatus::Validating;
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
