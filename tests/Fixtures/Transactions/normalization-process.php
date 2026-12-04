<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Ingestion\Models\ImportBatch;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Transactions\ExecutionFixture;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 6) {
    exit(2);
}

[, $mode, $name, $first, $second, $revision] = $argv;
DB::selectOne("SELECT set_config('application_name', ?, false)", [$name]);
Bus::fake([NormalizePreparedImport::class]);

$result = match ($mode) {
    'start' => ExecutionFixture::start(ImportBatch::query()->findOrFail((int) $first), User::query()->findOrFail((int) $second)),
    'claim' => app(TenantContext::class)->runForOrganization((int) $first,
        fn () => app(NormalizationLifecycle::class)->claim((int) $first, (int) $second, (int) $revision) !== null),
    'deliver' => ExecutionFixture::deliver((int) $first, (int) $second, (int) $revision),
    'sweep' => (static function (): int {
        Artisan::call('transactions:normalize-pending');

        return Bus::dispatched(NormalizePreparedImport::class)->count();
    })(),
};
echo json_encode($result, JSON_THROW_ON_ERROR);
