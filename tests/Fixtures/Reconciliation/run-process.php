<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Reconciliation\Actions\AdmitRun;
use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Actions\CancelReconciliation;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Execution\DispatchReconciliation;
use App\Modules\Reconciliation\Execution\ExecutionClaim;
use App\Modules\Reconciliation\Execution\ExecutionClaimLost;
use App\Modules\Reconciliation\Execution\ExecutionLifecycle;
use App\Modules\Reconciliation\Execution\ProcessingStage;
use App\Modules\Reconciliation\Jobs\ExecuteReconciliationRun;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Models\NormalizationExecution;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationAuthority;
use App\Modules\Transactions\Normalization\NormalizationClaim;
use App\Modules\Transactions\Normalization\PreparedPin;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || $app->configurationIsCached() || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'reconciliation_test' || config('database.connections.pgsql.url')
    || count($argv) !== 7) {
    exit(2);
}

[, $name, $mode, $userId, $organizationId, $recordId, $uuid] = $argv;
DB::selectOne("SELECT set_config('application_name', ?, false)", [$name]);
$tenant = app(TenantContext::class);

try {
    if ($mode === 'exec_dispatch') {
        Bus::fake([ExecuteReconciliationRun::class]);
        $result = app(DispatchReconciliation::class)->dispatch((int) $organizationId, (int) $recordId, 1);
    } elseif ($mode === 'exec_run') {
        $job = new ExecuteReconciliationRun((int) $organizationId, (int) $recordId, 1, $uuid);
        app()->call([$job, 'handle']);
        $result = true;
    } elseif ($mode === 'publish') {
        $result = $tenant->runForOrganization((int) $organizationId, function () use ($organizationId, $recordId): string {
            $execution = NormalizationExecution::query()->where('organization_id', (int) $organizationId)->findOrFail((int) $recordId);
            $pin = new PreparedPin($execution->organization_id, $execution->data_source_id, $execution->import_batch_id,
                $execution->import_validation_id, $execution->parsing_revision, app(NormalizationAuthority::class)->evaluatorVersion($execution));
            app(CommitNormalization::class)->publish(new NormalizationClaim(
                $pin, $execution->id, $execution->work_revision, $execution->lease_token, $execution->last_source_position,
            ));

            return $execution->refresh()->status->value;
        });
    } else {
        $user = User::query()->findOrFail((int) $userId);
        $result = $tenant->runForMember($user, (int) $organizationId, function () use ($mode, $user, $recordId, $uuid): array {
            if ($mode === 'exec_claim') {
                $claim = app(ExecutionLifecycle::class)->claim($user, app(TenantContext::class)->organizationId(), (int) $recordId, 1, $uuid);

                return ['claimed' => $claim !== null];
            }
            if ($mode === 'exec_page') {
                $claim = new ExecutionClaim(app(TenantContext::class)->organizationId(), (int) $recordId, 1, $uuid);
                $page = app(ExecutionLifecycle::class)->page($claim) ?? throw new ExecutionClaimLost;
                $action = $page->stage === ProcessingStage::Load ? app(LoadRunInputs::class) : app(AdvanceMatching::class);
                $action->execute($user, (int) $recordId, $page);

                return ['advanced' => true];
            }
            $run = match ($mode) {
                'cancel' => app(CancelReconciliation::class)->execute($user, (int) $recordId),
                'apply' => app(ApplyReconciliation::class)->execute($user, (int) $recordId)->run,
                'matching' => app(AdvanceMatching::class)->execute($user, (int) $recordId),
                'load' => app(LoadRunInputs::class)->execute($user, (int) $recordId),
                default => app(AdmitRun::class)->execute($user, new RunRequest((int) $recordId, '2026-09-17', '2026-10-10', '2026-09-17', '2026-10-11', null, $uuid)),
            };

            return ['id' => $run->id, 'left' => $run->left, 'right' => $run->right, 'revision' => $run->allocationRevision,
                'searched_left' => $run->searchedLeft, 'matching_stage' => $run->matchingStage->value,
                'applied_left' => $run->appliedLeft, 'accepted_count' => $run->acceptedCount, 'withheld_count' => $run->withheldCount];
        });
    }
} catch (AuthorizationException) {
    $result = 'denied';
} catch (ExecutionClaimLost) {
    $result = 'claim_lost';
} catch (QueryException $failure) {
    if (($failure->errorInfo[0] ?? null) !== '55P03') {
        throw $failure;
    }
    $result = 'lock_timeout';
} catch (LogicException $failure) {
    if ($mode !== 'cancel') {
        throw $failure;
    }
    $result = 'not_cancellable';
} catch (ValidationException $failure) {
    $result = array_keys($failure->errors());
}
echo json_encode($result, JSON_THROW_ON_ERROR);
