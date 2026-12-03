<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Ingestion\Actions\UploadImportBatch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 6) {
    exit(2);
}

[, $actor, $organization, $source, $file, $storage] = $argv;
config(['filesystems.disks.ingestion.root' => $storage, 'ingestion.disk' => 'ingestion']);

try {
    $result = app(UploadImportBatch::class)->execute(
        User::query()->findOrFail((int) $actor),
        (int) $organization,
        (int) $source,
        new UploadedFile($file, 'concurrent.csv', test: true),
    );
} catch (ValidationException $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(3);
}

echo json_encode(['id' => $result->batch->id, 'created' => $result->created], JSON_THROW_ON_ERROR);
