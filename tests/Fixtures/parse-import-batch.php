<?php

declare(strict_types=1);

use App\Modules\Ingestion\Enums\ImportFileFormat;
use App\Modules\Ingestion\Jobs\ParseImportBatch;
use App\Modules\Ingestion\Parsing\ParseLimits;
use App\Modules\Ingestion\Parsing\ParserProfile;
use App\Modules\Ingestion\Parsing\SourceParser;
use App\Modules\Ingestion\Parsing\SourceParsers;
use App\Modules\Ingestion\Parsing\SourceRecord;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 6) {
    exit(2);
}

[, $organization, $batch, $revision, $storage, $barrier] = $argv;
config(['filesystems.disks.ingestion.root' => $storage, 'ingestion.disk' => 'ingestion', 'ingestion.parsing.batchRows' => 1]);
$app->instance(SourceParsers::class, new class($barrier) extends SourceParsers
{
    public function __construct(private string $barrier) {}

    public function forFormat(ImportFileFormat $format): SourceParser
    {
        return new class(parent::forFormat($format), $this->barrier) implements SourceParser
        {
            public function __construct(private SourceParser $parser, private string $barrier) {}

            public function parse($snapshot, ParserProfile $profile, ParseLimits $limits, Closure $accept): array
            {
                return $this->parser->parse($snapshot, $profile, $limits, function (SourceRecord $row) use ($accept): void {
                    $accept($row);
                    if ($row->position !== 3) {
                        return;
                    }

                    touch($this->barrier.'/ready');
                    $deadline = microtime(true) + 15;
                    while (! is_file($this->barrier.'/release') && microtime(true) < $deadline) {
                        usleep(25000);
                        clearstatcache();
                    }
                });
            }
        };
    }
});

Bus::dispatchSync(new ParseImportBatch((int) $organization, (int) $batch, (int) $revision));
