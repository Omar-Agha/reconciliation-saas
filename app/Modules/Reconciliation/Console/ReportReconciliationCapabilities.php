<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Console;

use App\Modules\Reconciliation\Jobs\ReportReconciliationWorkerCapabilities;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

final class ReportReconciliationCapabilities extends Command
{
    protected $signature = 'reconciliation:capabilities {--worker : Probe a worker on the default Horizon queue}';

    protected $description = 'Report loaded reconciliation versions and release, or enqueue a worker capability probe';

    public function handle(): int
    {
        if ($this->option('worker')) {
            $id = (string) Str::uuid();
            Bus::dispatch((new ReportReconciliationWorkerCapabilities($id))->onConnection('redis')->onQueue('default'));
            $this->line($id);
        } else {
            $this->line(json_encode(ReportReconciliationWorkerCapabilities::capabilities(), JSON_THROW_ON_ERROR));
        }

        return self::SUCCESS;
    }
}
