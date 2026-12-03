<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

use App\Models\User;
use App\Modules\Ingestion\Enums\ValidationStatus;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Ingestion\Models\ImportValidation;
use App\Modules\Ingestion\Models\ImportValidationError;
use Illuminate\Support\Str;

final class ValidationWork
{
    public static function clearDiagnostics(ImportValidation $validation): void
    {
        ImportValidationError::query()->where('organization_id', $validation->organization_id)
            ->where('import_batch_id', $validation->import_batch_id)->where('import_validation_id', $validation->id)->delete();
    }

    public static function interrupt(ImportBatch $batch, ValidationStatus $outcome): ?ImportValidation
    {
        $validation = $batch->validations()->lockForUpdate()->find($batch->current_validation_id);
        if ($validation?->status !== ValidationStatus::Pending) {
            return null;
        }

        self::clearDiagnostics($validation);
        $validation->status = $outcome;
        $validation->completed_at = now()->toImmutable();
        $validation->save();

        return $validation;
    }

    public static function retry(ImportBatch $batch, ImportValidation $previous, User $actor): ImportValidation
    {
        $validation = $previous->replicate(['started_at', 'completed_at', 'summary']);
        $validation->request_key = (string) Str::uuid();
        $validation->revision = $batch->processing_revision + 1;
        $validation->status = ValidationStatus::Pending;
        $validation->created_at = now()->toImmutable();
        $validation->created_by_user_id = $actor->id;
        $validation->save();
        $batch->scheduleValidation($validation);

        return $validation;
    }
}
