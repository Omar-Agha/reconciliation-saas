<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Parsing\ParseLimits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ImportWorkLease
{
    /** @param array{organization_id:int,id:int} $scope */
    public static function lock(array $scope, int $revision, ImportBatchStatus $stage): ?ImportBatch
    {
        return ImportBatch::query()->where($scope)->where('status', $stage->value)
            ->where('processing_revision', $revision)->lockForUpdate()->first();
    }

    /** @param array{organization_id:int,id:int} $scope */
    public static function require(array $scope, int $revision, ImportBatchStatus $stage, string $token): ImportBatch
    {
        $batch = self::lock($scope, $revision, $stage);
        if ($batch === null || ! self::owns($batch, $token)) {
            throw new StaleImportWork;
        }

        return $batch;
    }

    public static function owns(ImportBatch $batch, string $token): bool
    {
        return $batch->parse_attempt_token === $token && self::isLive($batch);
    }

    public static function isLive(ImportBatch $batch): bool
    {
        if ($batch->reprocess_request_id === null) {
            return $batch->parse_lease_until?->isFuture() === true;
        }

        return DB::table('import_batches')->where(['organization_id' => $batch->organization_id, 'id' => $batch->id,
            'processing_revision' => $batch->processing_revision, 'parse_attempt_token' => $batch->parse_attempt_token])
            ->whereRaw('parse_lease_until > clock_timestamp()')->exists();
    }

    public static function fenceReprocessingStage(ImportBatch $batch, string $token): void
    {
        if ($batch->reprocess_request_id !== null) {
            // Queue the batch's deferred wall-clock check once for this staged chunk.
            DB::table('import_batches')->where(['organization_id' => $batch->organization_id, 'id' => $batch->id,
                'processing_revision' => $batch->processing_revision, 'parse_attempt_token' => $token])
                ->update(['parse_attempt_token' => $token]);
        }
    }

    public static function claim(ImportBatch $batch, string $token): void
    {
        $batch->parse_attempts++;
        $batch->parse_attempt_token = $token;
        $now = $batch->reprocess_request_id === null
            ? now()->toImmutable() : CarbonImmutable::parse((string) DB::scalar('SELECT clock_timestamp()::text'));
        $batch->parse_lease_until = $now->addSeconds(ParseLimits::LEASE_SECONDS);
        $batch->parse_due_at = $batch->parse_lease_until;
        $batch->save();
    }

    public static function postpone(ImportBatch $batch): void
    {
        $batch->clearParsingLease();
        $batch->parse_due_at = now()->toImmutable()->addSeconds(30 * $batch->parse_attempts);
        $batch->save();
    }
}
