<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Ingestion\Actions\ConfirmImport;
use App\Modules\Ingestion\Actions\StartImportValidation;
use App\Modules\Ingestion\Jobs\ValidateImportBatch;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 7) {
    exit(2);
}

[, $command, $organization, $batch, $argument, $actorId, $barrier] = $argv;
if ($command === 'work') {
    config(['ingestion.validation.chunk_rows' => 1]);
    DB::listen(static function (QueryExecuted $query) use ($barrier): void {
        static $reads = 0;
        if (! str_starts_with($query->sql, 'select "id", "cells" from "import_rows"') || ++$reads !== 2) {
            return;
        }
        touch($barrier);
        $deadline = microtime(true) + 15;
        while (! is_file($barrier.'.release') && microtime(true) < $deadline) {
            usleep(25000);
            clearstatcache();
        }
    });
    Bus::dispatchSync(new ValidateImportBatch((int) $organization, (int) $batch, (int) $argument));
} elseif (in_array($command, ['confirm', 'submit'], true)) {
    $actor = User::query()->findOrFail((int) $actorId);
    touch($barrier);
    $id = app(TenantContext::class)->runForMember($actor, (int) $organization, static fn (): int => match ($command) {
        'confirm' => app(ConfirmImport::class)->execute($actor, (int) $batch, (int) $argument)->id,
        'submit' => app(StartImportValidation::class)->execute($actor, (int) $batch, $argument, inlineMapping: [
            'bindings' => ['transaction_date' => 1, 'amount' => 2, 'currency' => 3],
            'settings' => ['date_format' => 'Y-m-d', 'amount_mode' => 'signed', 'positive_direction' => 'credit'],
        ])->id,
    });

    echo $id.PHP_EOL;
} else {
    exit(2);
}
