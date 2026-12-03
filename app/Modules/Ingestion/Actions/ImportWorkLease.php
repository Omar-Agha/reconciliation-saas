<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Actions;

use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Parsing\ParseLimits;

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
        return $batch->parse_attempt_token === $token && $batch->parse_lease_until?->isFuture() === true;
    }

    public static function claim(ImportBatch $batch, string $token): void
    {
        $batch->parse_attempts++;
        $batch->parse_attempt_token = $token;
        $batch->parse_lease_until = now()->toImmutable()->addSeconds(ParseLimits::LEASE_SECONDS);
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
