<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 7) {
    exit(2);
}

[, $name, $mode, $userId, $organizationId, $first, $second] = $argv;
DB::selectOne("SELECT set_config('application_name', ?, false)", [$name]);
$user = User::query()->findOrFail((int) $userId);
$manage = app(ManageConfigurations::class);

try {
    $result = app(TenantContext::class)->runForMember($user, (int) $organizationId, fn () => match ($mode) {
        'publish' => $manage->publishAndActivate($user, (int) $first, new MatchingPolicy(8, (int) $second))->number,
        'draft' => $manage->createDraft(
            $user, 'Concurrent collection', ReconciliationPurpose::OrderCollection,
            (int) $first, SourceRole::Orders, (int) $second, SourceRole::PaymentProvider, true,
        ),
    });
} catch (AuthorizationException) {
    $result = 'denied';
}
echo json_encode($result, JSON_THROW_ON_ERROR);
