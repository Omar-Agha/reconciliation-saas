<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ValidationDiagnostic;
use App\Modules\Ingestion\Enums\ValidationFailure;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Models\ImportValidationError;
use App\Modules\Ingestion\Models\MappingVersion;
use App\Modules\Ingestion\Validation\FinancialRowValidator;
use App\Modules\Ingestion\Validation\ImportValidationException;
use App\Modules\Ingestion\Validation\RepeatedSourceIdentifiers;
use App\Modules\Ingestion\Validation\ValidationWork;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * @phpstan-type BatchScope array{organization_id:int,id:int}
 * @phpstan-type Summary array{inspected:int,valid:int,invalid:int,blocking_errors:int,warnings:int,retained_rows:int,details_truncated:bool,batch_code:?string}
 * @phpstan-type Metrics array{summary:Summary,validation_seconds:float,database_read_seconds:float,fence_seconds:float,diagnostic_seconds:float,publication_seconds:float,total_seconds:float,php_peak_bytes:int}
 */
final readonly class RunImportValidation
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private TenantContext $context,
        private RecordAuditEvent $audit,
        private RepeatedSourceIdentifiers $repeated,
    ) {}

    /** @return Metrics|null */
    public function execute(int $batchId, int $revision): ?array
    {
        $started = hrtime(true);
        $scope = ['organization_id' => $this->context->organizationId(), 'id' => $batchId];
        $token = (string) Str::uuid();

        try {
            $work = DB::transaction(function () use ($scope, $revision, $token): ?array {
                $batch = ImportWorkLease::lock($scope, $revision, ImportBatchStatus::Validating);
                if ($batch === null || $batch->parse_lease_until?->isFuture() === true) {
                    return null;
                }
                $validation = $batch->validations()->lockForUpdate()->findOrFail($batch->current_validation_id);
                if ($batch->parse_attempts >= self::MAX_ATTEMPTS) {
                    $this->fail($batch, ValidationFailure::Infrastructure);

                    return null;
                }
                ValidationWork::clearDiagnostics($validation);
                if ($validation->started_at === null) {
                    $validation->started_at = now()->toImmutable();
                    $validation->save();
                }
                ImportWorkLease::claim($batch, $token);

                return [$batch, $validation];
            });
            if ($work === null) {
                return null;
            }

            return $this->scan($scope, $work[0], $work[1], $token, $started);
        } catch (StaleImportWork) {
            return null;
        } catch (ImportValidationException $exception) {
            $failure = $exception->failure;
        } catch (Throwable $exception) {
            Log::warning('Import validation infrastructure failure.', $scope + ['kind' => $exception::class]);
            $failure = ValidationFailure::Infrastructure;
        }

        try {
            DB::transaction(function () use ($scope, $revision, $token, $failure): void {
                $batch = ImportWorkLease::lock($scope, $revision, ImportBatchStatus::Validating);
                if ($batch === null || ! ImportWorkLease::owns($batch, $token)) {
                    return;
                }
                if ($failure === ValidationFailure::Infrastructure && $batch->parse_attempts < self::MAX_ATTEMPTS) {
                    ImportWorkLease::postpone($batch);

                    return;
                }

                $this->fail($batch, $failure);
            });
        } catch (Throwable $exception) {
            Log::warning('Import validation failure will be recovered after the lease expires.', $scope + ['kind' => $exception::class]);
        }

        return null;
    }

    /** @param BatchScope $scope @return Metrics */
    private function scan(array $scope, ImportBatch $batch, ImportValidation $validation, string $token, int $started): array
    {
        $deadline = $started + ((int) config('ingestion.validation.seconds')) * 1_000_000_000;
        $chunk = (int) config('ingestion.validation.chunk_rows');
        $expected = $batch->parser_metadata['record_count'] ?? null;
        if ($validation->validator_version !== FinancialRowValidator::VERSION || ! is_int($expected)) {
            throw new ImportValidationException(ValidationFailure::Contract);
        }
        if ($expected > config('ingestion.validation.max_rows')) {
            throw new ImportValidationException(ValidationFailure::Limit);
        }

        $begin = hrtime(true);
        $settings = $validation->effective_settings;
        $detailLimit = $settings['diagnostic_limit'];
        $configuration = $validation->inline_mapping ?? MappingVersion::query()
            ->where('organization_id', $batch->organization_id)->where('data_source_id', $batch->data_source_id)
            ->findOrFail($validation->mapping_version_id)->configuration;
        $bindings = $configuration['bindings'];
        $evaluator = new FinancialRowValidator($bindings, $settings);
        $duplicates = $settings['stable_external_id'] ? $this->repeated->find($validation, $bindings['external_id']) : [];
        $read = hrtime(true) - $begin;
        $fencing = $diagnostics = $inspected = $valid = $invalid = $errors = $warnings = $retained = $lastId = 0;
        $truncated = false;
        $query = ImportRow::query()->published($batch->organization_id, $batch->id)
            ->where('processing_revision', $validation->parsing_revision)->orderBy('id')->limit($chunk);

        while (true) {
            $this->checkDeadline($deadline);
            $beforeRead = hrtime(true);
            $rows = (clone $query)->where('id', '>', $lastId)->get(['id', 'cells']);
            $read += hrtime(true) - $beforeRead;
            if ($rows->isEmpty()) {
                break;
            }

            $pending = [];
            foreach ($rows as $row) {
                $lastId = $row->id;
                $result = $evaluator->interpret($row->cells, isset($duplicates[$row->id]));
                $inspected++;
                $valid += (int) ($result['errors'] === 0);
                $invalid += (int) ($result['errors'] > 0);
                $errors += $result['errors'];
                $warnings += $result['warnings'];

                if ($result['issues'] !== []) {
                    if ($retained < $detailLimit) {
                        $pending[] = ['organization_id' => $batch->organization_id, 'import_batch_id' => $batch->id,
                            'import_validation_id' => $validation->id, 'import_row_id' => $row->id, 'parsing_revision' => $validation->parsing_revision,
                            'issues' => json_encode($result['issues'], JSON_THROW_ON_ERROR)];
                        $retained++;
                    } else {
                        $truncated = true;
                    }
                }
            }

            $this->checkDeadline($deadline);
            $beforeWrite = hrtime(true);
            DB::transaction(function () use ($scope, $validation, $token, $pending): void {
                ImportWorkLease::require($scope, $validation->revision, ImportBatchStatus::Validating, $token);
                if ($pending !== []) {
                    ImportValidationError::query()->insert($pending);
                }
            });
            if ($pending === []) {
                $fencing += hrtime(true) - $beforeWrite;
            } else {
                $diagnostics += hrtime(true) - $beforeWrite;
            }
            if ($rows->count() < $chunk) {
                break;
            }
        }

        if ($inspected !== $expected) {
            throw new ImportValidationException(ValidationFailure::Contract);
        }
        $this->checkDeadline($deadline);
        $batchCode = $inspected === 0 ? ValidationDiagnostic::EmptyDataset->value : null;
        $summary = [
            'inspected' => $inspected, 'valid' => $valid, 'invalid' => $invalid,
            'blocking_errors' => $errors + (int) ($batchCode !== null), 'warnings' => $warnings,
            'retained_rows' => $retained, 'details_truncated' => $truncated, 'batch_code' => $batchCode,
        ];
        $beforePublication = hrtime(true);
        $this->publish($scope, $validation, $token, $summary);
        $finished = hrtime(true);

        return [
            'summary' => $summary,
            'validation_seconds' => ($beforePublication - $begin - $read - $diagnostics - $fencing) / 1e9,
            'database_read_seconds' => $read / 1e9,
            'fence_seconds' => $fencing / 1e9,
            'diagnostic_seconds' => $diagnostics / 1e9,
            'publication_seconds' => ($finished - $beforePublication) / 1e9,
            'total_seconds' => ($finished - $started) / 1e9,
            'php_peak_bytes' => memory_get_peak_usage(true),
        ];
    }

    /** @param BatchScope $scope @param Summary $summary */
    private function publish(array $scope, ImportValidation $validation, string $token, array $summary): void
    {
        DB::transaction(function () use ($scope, $validation, $token, $summary): void {
            $batch = ImportWorkLease::require($scope, $validation->revision, ImportBatchStatus::Validating, $token);
            $current = $batch->validations()->lockForUpdate()->findOrFail($batch->current_validation_id);
            if ($current->id !== $validation->id || $current->status !== ValidationStatus::Pending) {
                throw new StaleImportWork;
            }

            $passed = $summary['blocking_errors'] === 0;
            $current->status = $passed ? ValidationStatus::Passed : ValidationStatus::Invalid;
            $current->completed_at = now()->toImmutable();
            $current->summary = $summary;
            $current->save();

            $batch->status = $passed ? ImportBatchStatus::Ready : ImportBatchStatus::AwaitingMapping;
            $batch->clearParsingLease();
            $batch->save();
            $this->audit->execute(AuditAction::ImportValidationCompleted, $current, organization: $this->context->organization(), metadata: [
                'status' => $current->status->value, 'inspected' => $summary['inspected'], 'valid' => $summary['valid'],
                'invalid' => $summary['invalid'], 'blocking_errors' => $summary['blocking_errors'], 'warnings' => $summary['warnings'],
            ], actorLabel: 'job:validate-import');
        });
    }

    private function fail(ImportBatch $batch, ValidationFailure $failure): void
    {
        $validation = ValidationWork::interrupt($batch, ValidationStatus::Failed);
        if ($validation === null) {
            throw new StaleImportWork;
        }

        $batch->status = ImportBatchStatus::Failed;
        $batch->failure_code = $failure;
        $batch->processing_revision++;
        $batch->clearParsingLease();
        $batch->save();
        $this->audit->execute(AuditAction::ImportValidationFailed, $validation, organization: $this->context->organization(),
            metadata: ['failure_code' => $failure->value], actorLabel: 'job:validate-import');
    }

    private function checkDeadline(int $deadline): void
    {
        if (hrtime(true) >= $deadline) {
            throw new ImportValidationException(ValidationFailure::Limit);
        }
    }
}
