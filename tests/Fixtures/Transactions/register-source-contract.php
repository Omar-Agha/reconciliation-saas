<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RegisterTransactionSourceContract;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Normalization\SourceIdentityBasis;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 4) {
    exit(2);
}

[, $actorId, $organizationId, $sourceId] = array_map('intval', $argv);
$actor = User::query()->findOrFail($actorId);
DB::statement("SET application_name = 'phase33_contract_contender'");
$contract = app(TenantContext::class)->runForMember($actor, $organizationId,
    fn () => app(RegisterTransactionSourceContract::class)->execute(
        $actor, $sourceId, TransactionIdentityMode::StableExternal, new SourceIdentityBasis('provider account', 'settlement event id', 'account lifetime'),
    ));

echo (string) $contract->id;
