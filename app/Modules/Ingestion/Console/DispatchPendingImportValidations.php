<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Console;

use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Ingestion\Models\ImportBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Throwable;

final class DispatchPendingImportValidations extends Command
{
    protected $signature = 'ingestion:validate-pending';

    protected $description = 'Queue due import validation requests and recover expired worker leases';

    public function handle(): int
    {
        $now = now();
        $due = ImportBatch::query()->where('status', ImportBatchStatus::Validating->value)
            ->where('parse_due_at', '<=', $now);
        $dispatchFailed = false;

        foreach ((clone $due)->orderBy('parse_due_at')->orderBy('id')->limit(100)->get() as $batch) {
            $reserved = (clone $due)->whereKey($batch->id)->where('organization_id', $batch->organization_id)
                ->where('processing_revision', $batch->processing_revision)
                ->update(['parse_due_at' => $now->copy()->addMinutes(2)]);

            if ($reserved !== 1) {
                continue;
            }

            try {
                Bus::dispatch(new ValidateImportBatch($batch->organization_id, $batch->id, $batch->processing_revision));
            } catch (Throwable) {
                $dispatchFailed = true;
            }
        }

        if ($dispatchFailed) {
            $this->error('Some import validations could not be dispatched. Their reservations will expire.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
