<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportRow;
use App\Modules\Ingestion\Parsing\ParseException;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Ingestion\Parsing\ParserSpool;
use App\Modules\Ingestion\Parsing\SourceParsers;
use App\Modules\Ingestion\Parsing\SourceRecord;
use App\Modules\Ingestion\Storage\EvidenceException;
use App\Modules\Ingestion\Storage\EvidenceStorage;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class RunImportParse
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private TenantContext $context,
        private EvidenceStorage $storage,
        private RecordAuditEvent $audit,
        private SourceParsers $parsers,
    ) {}

    /** @return array{records:int, extraction_seconds:float, insertion_seconds:float, total_seconds:float, php_peak_bytes:int}|null */
    public function execute(int $batchId, int $revision): ?array
    {
        $started = hrtime(true);
        $limits = ParseLimits::configured();
        $organization = $this->context->organization();
        $scope = ['organization_id' => $organization->id, 'id' => $batchId];
        $token = (string) Str::uuid();

        try {
            $batch = DB::transaction(function () use ($scope, $revision, $token): ?ImportBatch {
                $batch = $this->lockBatch($scope, $revision);
                if ($batch === null || $batch->parse_lease_until?->isFuture() === true) {
                    return null;
                }
                $this->discardStage($batch);
                if ($batch->parse_attempts >= self::MAX_ATTEMPTS) {
                    $this->finishFailure($batch, ParsingFailure::Infrastructure);

                    return null;
                }

                $batch->parse_attempts++;
                $batch->parse_attempt_token = $token;
                $batch->parse_lease_until = now()->toImmutable()->addSeconds(ParseLimits::LEASE_SECONDS);
                $batch->parse_due_at = $batch->parse_lease_until;
                $batch->save();

                return $batch;
            });
            if ($batch === null) {
                return null;
            }

            return $this->parse($batch, $token, $limits, $started);
        } catch (StaleImportParse) {
            return null;
        } catch (EvidenceException|ParseException $exception) {
            $failure = $exception->failure;
        } catch (Throwable $exception) {
            // Database exception messages can interpolate cells and header metadata.
            Log::warning('Import parser infrastructure failure.', [
                'batch_id' => $batchId, 'organization_id' => $organization->id, 'kind' => $exception::class,
            ]);
            $failure = ParsingFailure::Infrastructure;
        }

        try {
            DB::transaction(function () use ($scope, $revision, $token, $failure): void {
                $batch = $this->lockBatch($scope, $revision);
                if ($batch === null || ! $this->ownsLease($batch, $token)) {
                    return;
                }
                if (in_array($failure, [ParsingFailure::Infrastructure, EvidenceFailure::Unreadable], true)
                    && $batch->parse_attempts < self::MAX_ATTEMPTS) {
                    $batch->clearParsingLease();
                    $batch->parse_due_at = now()->toImmutable()->addSeconds(30 * $batch->parse_attempts);
                    $batch->save();

                    return;
                }

                $this->discardStage($batch);
                $this->finishFailure($batch, $failure);
            });
        } catch (QueryException) {
            Log::warning('Import parser failure disposition was deferred to lease recovery.', [
                'batch_id' => $batchId, 'organization_id' => $organization->id,
            ]);
        }

        return null;
    }

    /** @return array{records:int, extraction_seconds:float, insertion_seconds:float, total_seconds:float, php_peak_bytes:int} */
    private function parse(ImportBatch $batch, string $token, ParseLimits $limits, int $started): array
    {
        if ($batch->parser_version !== ParserProfile::VERSION) {
            throw new ParseException(ParsingFailure::Unsupported);
        }
        $limits->check($batch->file_size <= $limits->fileBytes);
        $profile = ParserProfile::make($batch->file_format, $batch->parser_config ?? []);
        $scope = ['organization_id' => $batch->organization_id, 'id' => $batch->id];
        $revision = $batch->processing_revision;
        $buffer = [];
        $bytes = 0;
        $insertion = 0;
        $flush = function (array $pending) use (&$buffer, &$bytes, &$insertion, $scope, $revision, $token, $limits): void {
            if ($pending === []) {
                return;
            }
            $limits->check();
            $before = hrtime(true);
            DB::transaction(function () use ($pending, $scope, $revision, $token): void {
                $this->requireLease($scope, $revision, $token);
                ImportRow::query()->insert($pending);
            });
            $insertion += hrtime(true) - $before;
            $buffer = [];
            $bytes = 0;
        };

        $spool = new ParserSpool;
        try {
            $snapshot = $this->storage->verifiedSnapshot($batch, $limits->check(...), $spool->stream);
            $parseStart = hrtime(true);
            $metadata = $this->parsers->forFormat($batch->file_format)->parse($snapshot, $profile, $limits,
                function (SourceRecord $row) use ($batch, $revision, $limits, &$buffer, &$bytes, $flush): void {
                    $limits->check();
                    $encoded = json_encode($row->cells, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $size = strlen($encoded);
                    $limits->check($size <= $limits->batchBytes);
                    if (count($buffer) >= $limits->batchRows || $bytes + $size > $limits->batchBytes) {
                        $flush($buffer);
                    }
                    $buffer[] = ['organization_id' => $batch->organization_id, 'import_batch_id' => $batch->id,
                        'processing_revision' => $revision, 'source_position' => $row->position,
                        'first_line' => $row->firstLine, 'last_line' => $row->lastLine, 'cells' => $encoded];
                    $bytes += $size;
                });
            $flush($buffer);
            $elapsed = hrtime(true) - $parseStart;
        } finally {
            $spool->close();
        }

        $limits->check();
        $metadata['format'] = $batch->file_format->value;
        DB::transaction(function () use ($scope, $revision, $token, $metadata): void {
            $batch = $this->requireLease($scope, $revision, $token);
            if (ImportRow::query()->where('organization_id', $batch->organization_id)->where('import_batch_id', $batch->id)
                ->where('processing_revision', $revision)->count() !== $metadata['record_count']) {
                throw new ParseException(ParsingFailure::Infrastructure);
            }
            $batch->parser_metadata = $metadata;
            $batch->published_revision = $revision;
            $batch->evidence_verified_at = now()->toImmutable();
            $batch->status = ImportBatchStatus::AwaitingMapping;
            $batch->clearParsingLease();
            $batch->save();
            $this->audit->execute(AuditAction::ImportBatchParsed, $batch, organization: $this->context->organization(), metadata: [
                'parser_version' => $batch->parser_version, 'record_count' => $metadata['record_count'],
            ], actorLabel: 'job:parse-import-batch');
        });

        return [
            'records' => $metadata['record_count'],
            'extraction_seconds' => ($elapsed - $insertion) / 1e9,
            'insertion_seconds' => $insertion / 1e9,
            'total_seconds' => (hrtime(true) - $started) / 1e9,
            'php_peak_bytes' => memory_get_peak_usage(true),
        ];
    }

    /** @param array{organization_id:int,id:int} $scope */
    private function lockBatch(array $scope, int $revision): ?ImportBatch
    {
        return ImportBatch::query()->where($scope)->where('status', ImportBatchStatus::Parsing->value)
            ->where('processing_revision', $revision)->lockForUpdate()->first();
    }

    /** @param array{organization_id:int,id:int} $scope */
    private function requireLease(array $scope, int $revision, string $token): ImportBatch
    {
        $batch = $this->lockBatch($scope, $revision);
        if ($batch === null || ! $this->ownsLease($batch, $token)) {
            throw new StaleImportParse;
        }

        return $batch;
    }

    private function ownsLease(ImportBatch $batch, string $token): bool
    {
        return $batch->parse_attempt_token === $token && $batch->parse_lease_until?->isFuture() === true;
    }

    private function discardStage(ImportBatch $batch): void
    {
        ImportRow::query()->where('organization_id', $batch->organization_id)->where('import_batch_id', $batch->id)
            ->where('processing_revision', $batch->processing_revision)->delete();
    }

    private function finishFailure(ImportBatch $batch, EvidenceFailure|ParsingFailure $failure): void
    {
        $batch->clearParsingLease();
        $batch->status = ImportBatchStatus::Failed;
        $batch->failure_code = $failure;
        $batch->processing_revision++;
        $batch->save();
        $this->audit->execute(AuditAction::ImportBatchFailed, $batch, organization: $this->context->organization(), metadata: [
            'failure_code' => $failure->value,
        ], actorLabel: 'job:parse-import-batch');
    }
}
