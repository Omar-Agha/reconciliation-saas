<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Ingestion\Actions\ManageImportReprocessing;
use App\Modules\Ingestion\Enums\ReprocessingReason;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 8) {
    exit(2);
}

[, $actor, $organization, $source, $batch, $base, $workflow, $request] = $argv;
config(['ingestion.reprocessing.enabled' => true]);
DB::statement("SET application_name = 'ingestion-reprocessing-race'");
$user = User::query()->findOrFail((int) $actor);

try {
    $result = app(TenantContext::class)->runForMember($user, (int) $organization, fn () => app(ManageImportReprocessing::class)
        ->start($user, (int) $source, (int) $batch, (int) $base, (int) $workflow, $request, ReprocessingReason::EmptyRowPolicy, true));
    echo $result->processing_revision;
} catch (AuthorizationException) {
    exit(4);
} catch (ValidationException) {
    exit(3);
}
