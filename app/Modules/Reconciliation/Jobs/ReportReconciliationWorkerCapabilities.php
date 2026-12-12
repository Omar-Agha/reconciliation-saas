<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Jobs;

use App\Modules\Reconciliation\Execution\ExecutionVersions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

final class ReportReconciliationWorkerCapabilities implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $probeId) {}

    /** @return array{release:?string,pid:int|false,loaded:array<string,int>} */
    public static function capabilities(): array
    {
        $release = config('reconciliation.worker_release');

        return [
            'release' => is_string($release) && preg_match('/\A[A-Za-z0-9._-]{1,80}\z/', $release) ? $release : null,
            'pid' => getmypid(),
            'loaded' => ExecutionVersions::loaded(),
        ];
    }

    public function handle(): void
    {
        Log::info('reconciliation.worker_capabilities', ['probe_id' => $this->probeId] + self::capabilities());
    }
}
