<?php

declare(strict_types=1);

use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Execution\DispatchReconciliation;
use App\Modules\Reconciliation\Execution\ExecutionClaimLost;
use App\Modules\Reconciliation\Execution\ExecutionFailure;
use App\Modules\Reconciliation\Execution\ExecutionLifecycle;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\RunStage;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\RunExecutionFixture as Execution;
use Tests\Fixtures\Reconciliation\RunFixture;

function admitAtStructuralSearch(RunFixture $fixture): RunDetails
{
    $run = $fixture->admit();

    return $fixture->asMember(function () use ($fixture, $run): RunDetails {
        while ($run->stage === RunStage::LoadingInputs) {
            $run = app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
        }

        return app(AdvanceMatching::class)->execute($fixture->actor, $run->id);
    });
}

function withObservationLock(Closure $operation): void
{
    config(['database.connections.search_blocker' => config('database.connections.pgsql')]);
    $blocker = DB::connection('search_blocker');
    $blocker->beginTransaction();
    try {
        $blocker->statement('LOCK TABLE transaction_observations IN ACCESS EXCLUSIVE MODE');
        $operation();
    } finally {
        $blocker->rollBack();
        DB::purge('search_blocker');
    }
}

afterEach(function (): void {
    DB::statement('TRUNCATE reconciliation_purposes CASCADE');
});

it('retries a blocked candidate probe from its original durable checkpoint and seals the exact report once', function (): void {
    $fixture = ApplyFixture::pair(2);
    $run = admitAtStructuralSearch($fixture);
    $old = Execution::reserve($run);
    $before = Execution::execution($run);
    withObservationLock(fn () => Execution::deliver($old));
    $blocked = Execution::execution($run);

    expect($blocked->state)->toBe(ExecutionState::Pending)
        ->and($blocked->failure)->toBe(ExecutionFailure::LockContention)
        ->and($blocked->progress)->toBe($before->progress)
        ->and($blocked->revision)->toBe($before->revision)
        ->and($blocked->no_progress_failures)->toBe(1)
        ->and(app(DispatchReconciliation::class)->dispatch($run->organizationId, $run->id, $blocked->revision))->toBeFalse()
        ->and(DB::table('reconciliation_run_findings')->count())->toBe(0)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(0);

    Execution::pendingDue($run);
    $replacement = Execution::reserve($run);
    Execution::deliver($old);
    Execution::deliver($replacement);
    Execution::deliver($replacement);
    $completed = Execution::execution($run);
    expect($completed->state)->toBe(ExecutionState::Completed)
        ->and($completed->revision)->toBe($before->revision)
        ->and($completed->claims)->toBe(2)
        ->and($completed->no_progress_failures)->toBe(0)
        ->and(DB::table('reconciliation_runs')->sole(['left_cutoff', 'right_cutoff', 'configuration_version_id']))
        ->toEqual((object) ['left_cutoff' => $run->left['cutoff'], 'right_cutoff' => $run->right['cutoff'], 'configuration_version_id' => $fixture->versionId])
        ->and(DB::table('reconciliation_run_findings')->where('outcome', 'proposal')->count())->toBe(4)
        ->and(DB::table('reconciliation_run_findings')->count())->toBe(4)
        ->and(DB::table('reconciliation_matches')->orderBy('opened_revision')->pluck('opened_revision')->all())->toBe([1, 2])
        ->and(DB::table('reconciliation_match_participants')->whereColumn('primary_minor', 'allocated_minor')->count())->toBe(4)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(4)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCompleted->value)->count())->toBe(1);

    $report = $fixture->asMember(fn () => app(FinancialResults::class)->report($fixture->actor, $run->id));
    $comparison = $report->comparison()['USD:2'];
    foreach (['left', 'right'] as $side) {
        expect($comparison['sides'][$side])->toMatchArray([
            'admitted' => 2, 'accepted' => 2, 'accepted_minor' => '1000', 'unresolved' => 0,
        ]);
    }
});

it('rolls back inserted findings and their cursor when the search lease expires before commit', function (): void {
    $fixture = ApplyFixture::pair(2);
    $run = admitAtStructuralSearch($fixture);
    $claim = Execution::claim($fixture, Execution::reserve($run));
    $progress = Execution::execution($run)->progress;
    $page = app(ExecutionLifecycle::class)->page($claim);
    $search = app(AdvanceMatching::class);

    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.slow_search_checkpoint() RETURNS trigger LANGUAGE plpgsql AS
        $$ BEGIN PERFORM pg_sleep(1.8); RETURN NEW; END; $$;
        CREATE TRIGGER slow_search_checkpoint AFTER UPDATE ON reconciliation_runs
        FOR EACH ROW WHEN (NEW.searched_left > OLD.searched_left)
        EXECUTE FUNCTION pg_temp.slow_search_checkpoint();
        SQL);
    try {
        Execution::lease($run, 1.4);
        expect(fn () => $fixture->asMember(fn () => $search->execute($fixture->actor, $run->id, $page)))
            ->toThrow(PDOException::class, 'lease expired before commit');
    } finally {
        DB::statement('DROP TRIGGER slow_search_checkpoint ON reconciliation_runs');
    }

    expect(Execution::execution($run)->progress)->toBe($progress)
        ->and(DB::table('reconciliation_runs')->where('id', $run->id)->value('searched_left'))->toBe(0)
        ->and(DB::table('reconciliation_run_findings')->count())->toBe(0)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0);

    expect(app(DispatchReconciliation::class)->dispatch($run->organizationId, $run->id, $claim->revision))->toBeFalse()
        ->and(Execution::execution($run)->state)->toBe(ExecutionState::Pending)
        ->and(Execution::execution($run)->failure)->toBe(ExecutionFailure::WorkerInterrupted);
    Execution::pendingDue($run);
    $replacement = Execution::reserve($run);
    expect(fn () => $fixture->asMember(fn () => $search->execute($fixture->actor, $run->id, $page)))
        ->toThrow(ExecutionClaimLost::class);
    Execution::deliver($replacement);

    expect(Execution::execution($run)->state)->toBe(ExecutionState::Completed)
        ->and(DB::table('reconciliation_run_findings')->count())->toBe(4)
        ->and(DB::table('reconciliation_matches')->count())->toBe(2)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(4);
});

it('preserves query timeout classification and exhausts three unchanged search attempts', function (): void {
    $fixture = ApplyFixture::pair();
    $run = admitAtStructuralSearch($fixture);
    $progress = Execution::execution($run)->progress;
    DB::connection()->beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
        if (str_contains($query, 'hit.evidence_count')) {
            // A shorter server statement timeout beats the existing 500 ms lock timeout on this one probe.
            $connection->statement("SET LOCAL statement_timeout = '40ms'");
        }
    });
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $delivery = Execution::reserve($run);
        withObservationLock(fn () => Execution::deliver($delivery));
        $execution = Execution::execution($run);
        expect($execution->progress)->toBe($progress)
            ->and($execution->no_progress_failures)->toBe($attempt)
            ->and($execution->state)->toBe($attempt < 3 ? ExecutionState::Pending : ExecutionState::Failed)
            ->and($execution->failure)->toBe($attempt < 3 ? ExecutionFailure::Infrastructure : ExecutionFailure::RetryExhausted);
        if ($attempt < 3) {
            Execution::pendingDue($run);
        }
    }
    expect(DB::table('reconciliation_run_findings')->count())->toBe(0)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0);
});

it('fails a non-retryable storage error closed and logs only the classified interruption', function (): void {
    $fixture = ApplyFixture::pair();
    $run = admitAtStructuralSearch($fixture);
    $progress = Execution::execution($run)->progress;
    Log::spy();
    DB::connection()->beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
        if (str_contains($query, 'hit.evidence_count')) {
            $connection->unprepared("DO \$\$ BEGIN RAISE SQLSTATE 'P0001' USING MESSAGE = 'private synthetic database error'; END \$\$");
        }
    });
    Execution::deliver(Execution::reserve($run));
    $execution = Execution::execution($run);
    expect($execution->state)->toBe(ExecutionState::Failed)
        ->and($execution->failure)->toBe(ExecutionFailure::InvalidContract)
        ->and($execution->progress)->toBe($progress)
        ->and(DB::table('reconciliation_run_findings')->count())->toBe(0)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0);
    Log::shouldHaveReceived('notice')->once()->with('reconciliation.execution_interrupted', [
        'organization_id' => $run->organizationId, 'run_id' => $run->id,
        'revision' => $execution->revision, 'reason' => ExecutionFailure::InvalidContract->value,
    ]);
});
