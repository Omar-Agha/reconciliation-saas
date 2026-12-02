<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Console;

use App\Modules\Ingestion\Enums\ImportBatchStatus;
use App\Modules\Ingestion\Jobs\VerifyImportEvidence;
use App\Modules\Ingestion\Models\ImportBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Throwable;

final class DispatchPendingEvidenceChecks extends Command
{
    protected $signature = 'ingestion:verify-pending';

    protected $description = 'Queue a bounded set of due original-evidence integrity checks';

    public function handle(): int
    {
        $now = now();
        $due = ImportBatch::query()->where('status', ImportBatchStatus::Uploaded->value)
            ->where('evidence_check_due_at', '<=', $now);
        $dispatchFailed = false;

        foreach ((clone $due)->orderBy('evidence_check_due_at')->orderBy('id')->limit(100)->get() as $batch) {
            // Reserve a short dispatch window. A crash or broker failure leaves the row eligible again.
            $reserved = (clone $due)->whereKey($batch->id)->where('organization_id', $batch->organization_id)
                ->where('processing_revision', $batch->processing_revision)
                ->update(['evidence_check_due_at' => $now->copy()->addMinutes(2)]);

            if ($reserved !== 1) {
                continue;
            }

            try {
                Bus::dispatch(new VerifyImportEvidence($batch->organization_id, $batch->id, $batch->processing_revision));
            } catch (Throwable) {
                $dispatchFailed = true;
            }
        }

        if ($dispatchFailed) {
            $this->error('Some evidence checks could not be dispatched. Their reservations will expire.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
