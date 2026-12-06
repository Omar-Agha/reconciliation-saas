<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Console;

use App\Modules\Ingestion\Jobs\ReportParserWorkerCapabilities;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

final class ReportParserCapabilities extends Command
{
    protected $signature = 'ingestion:parser-capabilities {--worker : Probe a worker on the default Horizon queue}';

    protected $description = 'Report the loaded parser versions and release, or enqueue a worker capability probe';

    public function handle(): int
    {
        if ($this->option('worker')) {
            $id = (string) Str::uuid();
            Bus::dispatch((new ReportParserWorkerCapabilities($id))->onConnection('redis')->onQueue('default'));
            $this->line($id);
        } else {
            $this->line(json_encode(ReportParserWorkerCapabilities::capabilities(), JSON_THROW_ON_ERROR));
        }

        return self::SUCCESS;
    }
}
