<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\RecordAuditEvent;
use App\Modules\Ingestion\Enums\EvidenceFailure;
use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Enums\ParsingFailure;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportParsePublication;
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

    private const WORKER_ACTOR = 'job:parse-import-batch';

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
                $batch = ImportWorkLease::lock($scope, $revision, ImportBatchStatus::Parsing);
                if ($batch === null || ImportWorkLease::isLive($batch)) {
                    return null;
                }
                $this->discardStage($batch);
                if ($batch->parse_attempts >= self::MAX_ATTEMPTS) {
                    $this->finishFailure($batch, ParsingFailure::Infrastructure);

                    return null;
                }

                ImportWorkLease::claim($batch, $token);

                return $batch;
            });
            if ($batch === null) {
                return null;
            }

            return $this->parse($batch, $token, $limits, $started);
        } catch (StaleImportWork) {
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
                $batch = ImportWorkLease::lock($scope, $revision, ImportBatchStatus::Parsing);
                if ($batch === null || ! ImportWorkLease::owns($batch, $token)) {
                    return;
                }
                if (in_array($failure, [ParsingFailure::Infrastructure, EvidenceFailure::Unreadable], true)
                    && $batch->parse_attempts < self::MAX_ATTEMPTS) {
                    ImportWorkLease::postpone($batch);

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
        $limits->check($batch->file_size <= $limits->fileBytes);
        $reprocessing = $batch->reprocess_request_id !== null;
        if ($reprocessing && ($batch->reprocess_base_revision !== $batch->published_revision
            || $batch->reprocess_revision !== $batch->processing_revision)) {
            throw new StaleImportWork;
        }
        $version = $reprocessing ? $batch->reprocess_parser_version : $batch->parser_version;
        $configuration = $reprocessing ? $batch->reprocess_parser_config : $batch->parser_config;
        $profile = ParserProfile::make($batch->file_format, $configuration ?? [], $version);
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
                $batch = ImportWorkLease::require($scope, $revision, ImportBatchStatus::Parsing, $token);
                ImportRow::query()->insert($pending);
                ImportWorkLease::fenceReprocessingStage($batch, $token);
            });
            $insertion += hrtime(true) - $before;
            $buffer = [];
            $bytes = 0;
        };

        $spool = new ParserSpool;
        try {
            $snapshot = $this->storage->verifiedSnapshot($batch, $limits->check(...), $spool->stream);
            $verifiedAt = now()->toImmutable();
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
        DB::transaction(function () use ($scope, $revision, $token, $metadata, $verifiedAt): void {
            $batch = ImportWorkLease::require($scope, $revision, ImportBatchStatus::Parsing, $token);
            $reprocessing = $batch->reprocess_request_id !== null;
            $request = $reprocessing ? $batch->reprocessingAudit() : [];
            $publication = new ImportParsePublication;
            $publication->organization_id = $batch->organization_id;
            $publication->data_source_id = $batch->data_source_id;
            $publication->import_batch_id = $batch->id;
            $publication->parsing_revision = $revision;
            $publication->parser_version = ($reprocessing ? $batch->reprocess_parser_version : $batch->parser_version) ?? throw new ParseException(ParsingFailure::Infrastructure);
            $publication->parser_config = ($reprocessing ? $batch->reprocess_parser_config : $batch->parser_config) ?? throw new ParseException(ParsingFailure::Infrastructure);
            $publication->parser_metadata = array_diff_key($metadata, ['header' => true, 'record_count' => true]);
            $publication->header_evidence = $metadata['header'];
            $publication->record_count = $metadata['record_count'];
            $publication->file_sha256 = $batch->file_sha256;
            $publication->file_size = $batch->file_size;
            $publication->evidence_verified_at = $verifiedAt;
            $publication->published_at = now()->toImmutable();
            $publication->actor_label = self::WORKER_ACTOR;
            $publication->save();

            $batch->parser_version = $publication->parser_version;
            $batch->parser_config = $publication->parser_config;
            $batch->parser_metadata = $publication->metadata();
            $batch->published_revision = $publication->parsing_revision;
            $batch->evidence_verified_at = $publication->evidence_verified_at;
            $batch->status = ImportBatchStatus::AwaitingMapping;
            $batch->clearParsingLease();
            if ($reprocessing) {
                $batch->clearReprocessing();
            }
            $batch->save();
            $action = $reprocessing ? AuditAction::ImportReprocessingCompleted : AuditAction::ImportBatchParsed;
            $this->audit->execute($action, $batch, organization: $this->context->organization(), metadata: $request + [
                'parser_version' => $publication->parser_version, 'record_count' => $publication->record_count,
            ], actorLabel: self::WORKER_ACTOR);
        });

        return [
            'records' => $metadata['record_count'],
            'extraction_seconds' => ($elapsed - $insertion) / 1e9,
            'insertion_seconds' => $insertion / 1e9,
            'total_seconds' => (hrtime(true) - $started) / 1e9,
            'php_peak_bytes' => memory_get_peak_usage(true),
        ];
    }

    private function discardStage(ImportBatch $batch): void
    {
        ImportRow::query()->staged($batch)->delete();
    }

    private function finishFailure(ImportBatch $batch, EvidenceFailure|ParsingFailure $failure): void
    {
        $batch->clearParsingLease();
        $batch->status = ImportBatchStatus::Failed;
        $batch->failure_code = $failure;
        $batch->processing_revision++;
        $batch->save();
        $action = $batch->reprocess_request_id === null ? AuditAction::ImportBatchFailed : AuditAction::ImportReprocessingFailed;
        $this->audit->execute($action, $batch, organization: $this->context->organization(), metadata: $batch->reprocessingAudit() + [
            'failure_code' => $failure->value,
        ], actorLabel: self::WORKER_ACTOR);
    }
}
