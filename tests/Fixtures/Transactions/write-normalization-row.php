<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Normalization\NormalizationClaim;
use App\Modules\Transactions\Normalization\PreparedPin;
use App\Modules\Transactions\Normalization\PreparedRow;
use App\Modules\Transactions\Normalization\WriteNormalizationOutcome;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 5) {
    exit(2);
}

[, $actorId, $organizationId, $batchId, $executionId] = array_map('intval', $argv);
$context = app(TenantContext::class);
$actor = User::query()->findOrFail($actorId);
$page = $context->runForMember($actor, $organizationId, fn () => app(PreparedImportQuery::class)->page($actor, $batchId, limit: 1));
$evidence = $page['evidence'];
$row = $page['rows'][0];
$pin = new PreparedPin($organizationId, $evidence['data_source_id'], $batchId, $evidence['validation_id'], $evidence['parsing_revision'], $evidence['validator_version']);
$token = DB::table('normalization_executions')->where('organization_id', $organizationId)->where('id', $executionId)->value('lease_token');
DB::statement("SET application_name = 'phase33_identity_contender'");
$result = $context->runForOrganization($organizationId, fn () => app(WriteNormalizationOutcome::class)->write(
    new NormalizationClaim($pin, $executionId, 1, $token),
    new PreparedRow($pin, $row['id'], $row['source_position'], $row['values'], $row['issues']),
));

echo json_encode(['id' => $result->transactionId, 'outcome' => $result->outcome->value], JSON_THROW_ON_ERROR);
