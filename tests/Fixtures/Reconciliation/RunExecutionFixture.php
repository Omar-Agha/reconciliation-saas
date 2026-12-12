<?php

declare(strict_types=1);

namespace Tests\Fixtures\Reconciliation;

use App\Modules\Reconciliation\Execution\DispatchReconciliation;
use App\Modules\Reconciliation\Execution\ExecutionClaim;
use App\Modules\Reconciliation\Execution\ExecutionLifecycle;
use App\Modules\Reconciliation\Jobs\ExecuteReconciliationRun;
use App\Modules\Reconciliation\Models\RunExecution;
use App\Modules\Reconciliation\Queries\RunDetails;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RunExecutionFixture
{
    public static function execution(RunDetails $run): RunExecution
    {
        return RunExecution::forRun($run->organizationId, $run->id)->firstOrFail();
    }

    public static function reserve(RunDetails $run): ExecuteReconciliationRun
    {
        Bus::fake([ExecuteReconciliationRun::class]);
        $revision = self::execution($run)->revision;
        if (! app(DispatchReconciliation::class)->dispatch($run->organizationId, $run->id, $revision)) {
            throw new RuntimeException('Run could not be reserved.');
        }
        $delivery = self::execution($run)->delivery_id ?? throw new RuntimeException('Missing delivery reservation.');

        return new ExecuteReconciliationRun($run->organizationId, $run->id, $revision, $delivery);
    }

    public static function claim(RunFixture $fixture, ExecuteReconciliationRun $job): ExecutionClaim
    {
        return $fixture->asMember(fn () => app(ExecutionLifecycle::class)
            ->claim($fixture->actor, $job->organizationId, $job->runId, $job->revision, $job->deliveryId))
            ?? throw new RuntimeException('Run could not be claimed.');
    }

    /** Test-only injection. Live Horizon drills use every production deadline. */
    public static function lease(RunDetails $run, float $seconds): void
    {
        DB::transaction(function () use ($run, $seconds): void {
            DB::statement('ALTER TABLE reconciliation_run_executions DISABLE TRIGGER reconciliation_execution_lifecycle');
            DB::update(<<<'SQL'
                WITH moment AS MATERIALIZED (SELECT clock_timestamp() + make_interval(secs => ?) AS until)
                UPDATE reconciliation_run_executions SET lease_until = moment.until, due_at = moment.until,
                    claimed_at = least(claimed_at, moment.until - interval '1 second')
                FROM moment WHERE (organization_id,run_id) = (?,?) AND state = 'processing'
                SQL, [$seconds, $run->organizationId, $run->id]);
            DB::statement('ALTER TABLE reconciliation_run_executions ENABLE TRIGGER reconciliation_execution_lifecycle');
        });
    }

    public static function pendingDue(RunDetails $run): void
    {
        RunExecution::forRun($run->organizationId, $run->id)->where('state', 'pending')->update([
            'available_at' => DB::raw("clock_timestamp() - interval '1 second'"),
            'due_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
    }

    public static function deliver(ExecuteReconciliationRun $job): void
    {
        app()->call([$job, 'handle']);
    }
}
