<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Exceptions\ReviewAction;
use App\Modules\Exceptions\ReviewCases;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.connections.pgsql.database') !== 'reconciliation_test') {
    exit(2);
}

[, $name, $mode, $user, $org, $membership, $target, $subject, $version] = $argv;
DB::selectOne("SELECT set_config('application_name', ?, false)", [$name]);
$actor = User::query()->findOrFail((int) $user);
try {
    $result = app(TenantContext::class)->runForMember($actor, (int) $org, fn () => match ($mode) {
        'finding' => app(ReviewCases::class)->finding($actor, (int) $membership, (string) Str::uuid(), (int) $target, RunSide::Right, (int) $subject, $version === '-' ? null : (int) $version),
        'note' => app(ReviewCases::class)->work($actor, (int) $membership, (string) Str::uuid(), (int) $target, (int) $version, (int) $subject, ReviewAction::Note, ['note' => 'Concurrent edit']),
    });
} catch (HttpExceptionInterface $error) {
    $result = ['status' => $error->getStatusCode()];
} catch (AuthorizationException) {
    $result = ['status' => 403];
}
echo json_encode($result, JSON_THROW_ON_ERROR);
