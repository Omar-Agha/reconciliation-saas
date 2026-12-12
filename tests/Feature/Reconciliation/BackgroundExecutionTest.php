<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Actions\CancelReconciliation;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Actions\RetryReconciliation;
use App\Modules\Reconciliation\Execution\DispatchReconciliation;
use App\Modules\Reconciliation\Execution\ExecutionClaimLost;
use App\Modules\Reconciliation\Execution\ExecutionFailure;
use App\Modules\Reconciliation\Execution\ExecutionLifecycle;
use App\Modules\Reconciliation\Execution\ExecutionState;
use App\Modules\Reconciliation\Execution\ProcessingStage;
use App\Modules\Reconciliation\Execution\RetryIntent;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Jobs\ExecuteReconciliationRun;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Queries\ReconciliationExecutionStatus;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\FinancialProcess;
use Tests\Fixtures\Reconciliation\RunExecutionFixture as Execution;
use Tests\Fixtures\Reconciliation\RunFixture;

afterEach(function (): void {
    // Roll back migrations only after removing synthetic test data from the dedicated database.
    if (Schema::hasTable('reconciliation_run_executions')) {
        DB::statement('TRUNCATE reconciliation_purposes CASCADE');
    }
});

it('recovers a lost reservation and runs identifier-only work through all stages without leaking member context', function (): void {
    $fixture = ApplyFixture::pair(2);
    $run = $fixture->admit();
    $before = DB::table('financial_transactions')->orderBy('id')->get()->all();
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Pending);
    $lost = Execution::reserve($run);
    expect(app(DispatchReconciliation::class)->sweep()['reserved'])->toBe(0);
    $snapshot = $fixture->asMember(fn () => app(ReconciliationExecutionStatus::class)->forRun($fixture->actor, $run->id));
    expect($snapshot->state)->toBe(ExecutionState::Pending)
        ->and(json_encode($snapshot))->not->toContain($lost->deliveryId);
    Execution::pendingDue($run);
    $valid = Execution::reserve($run);
    expect($valid->deliveryId)->not->toBe($lost->deliveryId);
    foreach ([$lost, new ExecuteReconciliationRun($valid->organizationId + 999, $run->id, 1, $valid->deliveryId),
        new ExecuteReconciliationRun($valid->organizationId, $run->id, 2, $valid->deliveryId),
        new ExecuteReconciliationRun($valid->organizationId, $run->id + 999, 1, $valid->deliveryId),
        new ExecuteReconciliationRun($valid->organizationId, $run->id, 1, 'forged')] as $invalid) {
        Execution::deliver($invalid);
    }
    expect(Execution::execution($run)->claims)->toBe(0);
    Execution::deliver($valid);
    Execution::deliver($valid);
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Completed)
        ->and(Execution::execution($run)->claims)->toBe(1)
        ->and(Execution::execution($run)->deliveries)->toBe(2)
        ->and(DB::table('reconciliation_matches')->count())->toBe(2)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(4)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCompleted->value)->count())->toBe(1)
        ->and(DB::table('financial_transactions')->orderBy('id')->get()->all())->toEqual($before)
        ->and(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
});

it('yields cleanly and exhausts only consecutive expired claims without durable progress', function (): void {
    $fixture = ApplyFixture::pair();
    $run = $fixture->admit();
    $initial = Execution::reserve($run);
    $claim = Execution::claim($fixture, $initial);
    expect(app(ExecutionLifecycle::class)->finish($claim))->toBeTrue()
        ->and(Execution::execution($run)->no_progress_failures)->toBe(0);
    for ($i = 1; $i <= 3; $i++) {
        $delivery = Execution::reserve($run);
        $claim = Execution::claim($fixture, $delivery);
        Execution::lease($run, -1.0);
        expect(app(DispatchReconciliation::class)->dispatch($run->organizationId, $run->id, 1))->toBeFalse()
            ->and(Execution::execution($run)->no_progress_failures)->toBe($i);
        if ($i < 3) {
            expect(Execution::execution($run)->state)->toBe(ExecutionState::Pending)
                ->and(app(DispatchReconciliation::class)->dispatch($run->organizationId, $run->id, 1))->toBeFalse();
            Execution::pendingDue($run);
        }
    }
    expect(Execution::execution($run)->failure)->toBe(ExecutionFailure::RetryExhausted);
    $independent = RunFixture::create()->admit();
    Execution::deliver(Execution::reserve($independent));
    expect(Execution::execution($independent)->state)->toBe(ExecutionState::Completed)
        ->and(Execution::execution($run)->state)->toBe(ExecutionState::Failed);
    expect($fixture->asMember(fn () => app(RetryReconciliation::class)->execute($fixture->actor, $run->id, RetryIntent::Retry)))->toBe(2);
    Execution::deliver($initial);
    expect(Execution::execution($run)->revision)->toBe(2)
        ->and(Execution::execution($run)->no_progress_failures)->toBe(0);
    Execution::deliver(Execution::reserve($run));
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Completed)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunRetried->value)->count())->toBe(1);
});

it('rejects a lease that expires after financial writes and resumes only with a replacement token', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($fixture);
    $job = Execution::reserve($run);
    $claim = Execution::claim($fixture, $job);
    $lifecycle = app(ExecutionLifecycle::class);
    $apply = app(ApplyReconciliation::class);
    $fixture->asMember(fn () => $apply->execute($fixture->actor, $run->id, $lifecycle->page($claim)));
    $oldPage = $lifecycle->page($claim);
    $previous = Execution::execution($run)->progress;
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.phase45_slow_checkpoint() RETURNS trigger LANGUAGE plpgsql AS
        $$ BEGIN PERFORM pg_sleep(1.8); RETURN NEW; END; $$;
        CREATE TRIGGER phase45_slow_checkpoint AFTER UPDATE ON reconciliation_runs
        FOR EACH ROW WHEN (NEW.applied_left > OLD.applied_left)
        EXECUTE FUNCTION pg_temp.phase45_slow_checkpoint();
        SQL);
    try {
        Execution::lease($run, 1.4);
        expect(fn () => $fixture->asMember(fn () => $apply->execute($fixture->actor, $run->id, $oldPage)))
            ->toThrow(PDOException::class, 'lease expired before commit');
    } finally {
        DB::statement('DROP TRIGGER phase45_slow_checkpoint ON reconciliation_runs');
    }
    expect(Execution::execution($run)->progress)->toBe($previous)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(0)
        ->and(DB::table('reconciliation_run_findings')->whereNotNull('apply_disposition')->count())->toBe(0)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationMatchAccepted->value)->count())->toBe(0)
        ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(0);

    $next = Execution::reserve($run);
    $replacement = Execution::claim($fixture, $next);
    expect($replacement->token)->not->toBe($claim->token)
        ->and(Execution::execution($run)->no_progress_failures)->toBe(0)
        ->and(fn () => $fixture->asMember(fn () => $apply->execute($fixture->actor, $run->id, $oldPage)))
        ->toThrow(ExecutionClaimLost::class);
    expect($fixture->asMember(fn () => $apply->execute($fixture->actor, $run->id, $lifecycle->page($replacement)))->run->acceptedCount)->toBe(1);
});

it('fences cancelled execution and forbids cancellation after the irreversible Apply transition', function (): void {
    $fixture = ApplyFixture::pair();
    $pending = $fixture->admit();
    $job = Execution::reserve($pending);
    $claim = Execution::claim($fixture, $job);
    $page = app(ExecutionLifecycle::class)->page($claim);
    $cancel = app(CancelReconciliation::class);
    expect($fixture->asMember(fn () => $cancel->execute($fixture->actor, $pending->id))->financialStage)->toBe(FinancialStage::Cancelled)
        ->and(Execution::execution($pending)->revision)->toBe(2)
        ->and(fn () => $fixture->asMember(fn () => app(LoadRunInputs::class)->execute($fixture->actor, $pending->id, $page)))
        ->toThrow(ExecutionClaimLost::class);
    Execution::deliver($job);
    expect(Execution::execution($pending)->state)->toBe(ExecutionState::Cancelled)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0);

    $run = ApplyFixture::evaluated($fixture);
    $claim = Execution::claim($fixture, Execution::reserve($run));
    $fixture->asMember(fn () => app(ApplyReconciliation::class)->execute($fixture->actor, $run->id, app(ExecutionLifecycle::class)->page($claim)));
    expect(fn () => $fixture->asMember(fn () => $cancel->execute($fixture->actor, $run->id)))->toThrow(LogicException::class);
});

it('adopts an authorization-blocked partial Apply and preserves previously committed actor and evidence history', function (): void {
    $ownerFixture = ApplyFixture::pair(40);
    $organization = $ownerFixture->left->fixture->source->organization;
    $analyst = User::factory()->create();
    $membership = addTestMember($organization, $analyst, OrganizationRole::Analyst);
    $fixture = new RunFixture($ownerFixture->left, $ownerFixture->right, $analyst, $organization->id,
        $ownerFixture->configurationId, $ownerFixture->versionId);
    $run = ApplyFixture::evaluated($fixture);
    $job = Execution::reserve($run);
    $claim = Execution::claim($fixture, $job);
    $lifecycle = app(ExecutionLifecycle::class);
    $apply = app(ApplyReconciliation::class);
    $retry = app(RetryReconciliation::class);
    expect(fn () => $ownerFixture->asMember(fn () => $retry->execute($ownerFixture->actor, $run->id, RetryIntent::Adopt)))
        ->toThrow(LogicException::class);

    $fixture->asMember(function () use ($fixture, $run, $claim, $lifecycle, $apply, $membership): void {
        $apply->execute($fixture->actor, $run->id, $lifecycle->page($claim));
        expect($apply->execute($fixture->actor, $run->id, $lifecycle->page($claim))->run->acceptedCount)->toBe(32);
        DB::transaction(function () use ($membership): void {
            DB::table('organizations')->where('id', $membership->organization_id)->lockForUpdate()->first();
            $membership->delete();
        });
        expect(fn () => $apply->execute($fixture->actor, $run->id, $lifecycle->page($claim)))->toThrow(AuthorizationException::class);
    });
    $lifecycle->blockIfUnauthorized($run->organizationId, $run->id, 1, $claim->token, true);
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Blocked);

    $viewer = User::factory()->create();
    addTestMember($organization, $viewer, OrganizationRole::Viewer);
    $otherAnalyst = User::factory()->create();
    addTestMember($organization, $otherAnalyst, OrganizationRole::Analyst);
    foreach ([$viewer, $otherAnalyst] as $unprivileged) {
        expect(fn () => app(TenantContext::class)->runForMember($unprivileged, $organization->id,
            fn () => $retry->execute($unprivileged, $run->id, RetryIntent::Adopt)))->toThrow(AuthorizationException::class);
    }

    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.phase45_reject_adoption() RETURNS trigger LANGUAGE plpgsql AS
        $$ BEGIN RAISE EXCEPTION 'Phase 4.5 adoption audit failure'; END; $$;
        CREATE TRIGGER phase45_reject_adoption AFTER INSERT ON audit_events
        FOR EACH ROW WHEN (NEW.action = 'reconciliation.run.adopted')
        EXECUTE FUNCTION pg_temp.phase45_reject_adoption();
        SQL);
    $adopt = fn () => $ownerFixture->asMember(fn () => $retry->execute($ownerFixture->actor, $run->id, RetryIntent::Adopt));
    try {
        expect($adopt)->toThrow(PDOException::class, 'adoption audit failure')
            ->and(Execution::execution($run)->actor_user_id)->toBe($fixture->actor->id)
            ->and(Execution::execution($run)->revision)->toBe(1);
    } finally {
        DB::statement('DROP TRIGGER phase45_reject_adoption ON audit_events');
    }
    expect($adopt())->toBe(2);
    Execution::deliver($job);
    Execution::deliver(Execution::reserve($run));
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Completed)
        ->and(DB::table('reconciliation_runs')->where('id', $run->id)->value('initiated_by_user_id'))->toBe($analyst->id)
        ->and(DB::table('reconciliation_matches')->where('actor_user_id', $analyst->id)->count())->toBe(32)
        ->and(DB::table('reconciliation_matches')->where('actor_user_id', $ownerFixture->actor->id)->count())->toBe(8)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(80)
        ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(40)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCompleted->value)->sole()->actor_user_id)->toBe($ownerFixture->actor->id);
    $ownerFixture->asMember(fn () => expect(app(FinancialResults::class)->report($ownerFixture->actor, $run->id)->run->acceptedCount)->toBe(40));
});

it('blocks an unverified executor and does not treat the job as tenant authority', function (): void {
    $fixture = ApplyFixture::pair();
    $run = $fixture->admit();
    $job = Execution::reserve($run);
    DB::table('users')->where('id', $fixture->actor->id)->update(['email_verified_at' => null]);
    Execution::deliver($job);
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Blocked)
        ->and(Execution::execution($run)->failure)->toBe(ExecutionFailure::AuthorityLost)
        ->and(Execution::execution($run)->claims)->toBe(0)
        ->and(DB::table('reconciliation_run_records')->count())->toBe(0)
        ->and(fn () => app(TenantContext::class)->organization())->toThrow(AuthorizationException::class);
});

it('fails a pinned unsupported worker version before acquiring financial work', function (): void {
    $fixture = ApplyFixture::pair();
    $run = $fixture->admit();
    DB::transaction(function () use ($run): void {
        DB::statement('ALTER TABLE reconciliation_runs DISABLE TRIGGER USER');
        DB::statement('ALTER TABLE reconciliation_runs DROP CONSTRAINT reconciliation_runs_engine_version_check');
        DB::table('reconciliation_runs')->where('id', $run->id)->update(['engine_version' => 2]);
        DB::statement('ALTER TABLE reconciliation_runs ENABLE TRIGGER USER');
    });
    Execution::deliver(Execution::reserve($run));
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Failed)
        ->and(Execution::execution($run)->failure)->toBe(ExecutionFailure::UnsupportedVersion)
        ->and(Execution::execution($run)->claims)->toBe(0)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0);
});

it('keeps the original source cutoff and policy after later publication, edits and archive', function (): void {
    $fixture = ApplyFixture::pair();
    $run = $fixture->admit();
    $claim = Execution::claim($fixture, Execution::reserve($run));
    $lifecycle = app(ExecutionLifecycle::class);
    $fixture->asMember(fn () => app(LoadRunInputs::class)->execute($fixture->actor, $run->id, $lifecycle->page($claim)));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R2,K1,,,,,,C\n"));
    $fixture->asMember(function () use ($fixture): void {
        $configurations = app(ManageConfigurations::class);
        $configurations->publishAndActivate($fixture->actor, $fixture->configurationId,
            new MatchingPolicy(8, 1));
        $configurations->archive($fixture->actor, $fixture->configurationId);
        app(ManageDataSources::class)->archive($fixture->actor, $fixture->right->fixture->source->id);
    });

    expect($lifecycle->finish($claim))->toBeTrue();
    Execution::deliver(Execution::reserve($run));
    expect(Execution::execution($run)->state)->toBe(ExecutionState::Completed)
        ->and(Execution::execution($run)->claims)->toBe(2)
        ->and(DB::table('reconciliation_matches')->sole()->configuration_version_id)->toBe($run->configurationVersionId)
        ->and(DB::table('reconciliation_runs')->where('id', $run->id)->value('right_count'))->toBe(1)
        ->and(DB::table('reconciliation_matches')->sole()->right_checked_cutoff)->toBeGreaterThan($run->right['cutoff']);
});

it('serializes independent dispatchers and exact same-run claim acquisition', function (): void {
    $fixture = ApplyFixture::pair();
    $run = $fixture->admit();
    Bus::fake([ExecuteReconciliationRun::class]);
    $dispatch = app(DispatchReconciliation::class);
    $class = FinancialProcess::class;
    $worker = $class::worker($fixture, 'phase45_dispatch_overlap', 'exec_dispatch', $run->id);
    try {
        DB::transaction(function () use ($run, $dispatch, $class, $worker): void {
            expect($dispatch->dispatch($run->organizationId, $run->id, 1))->toBeTrue();
            $worker->start();
            expect($class::result($worker))->toBeFalse();
            Bus::assertNotDispatched(ExecuteReconciliationRun::class);
        });
    } finally {
        $worker->stop();
    }
    Bus::assertDispatchedTimes(ExecuteReconciliationRun::class, 1);
    $delivery = Execution::execution($run)->delivery_id;
    $worker = new Process([
        PHP_BINARY, base_path('tests/Fixtures/Reconciliation/run-process.php'),
        'phase45_claim_race', 'exec_claim', (string) $fixture->actor->id, (string) $fixture->organizationId, (string) $run->id, $delivery,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test',
        'DB_URL' => '', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array'], timeout: 15);
    try {
        DB::transaction(function () use ($fixture, $run, $delivery, $class, $worker): void {
            expect(Execution::claim($fixture, new ExecuteReconciliationRun($run->organizationId, $run->id, 1, $delivery))->revision)->toBe(1);
            $class::waitForLock($worker, 'phase45_claim_race', 'reconciliation_runs');
        });
        expect($class::result($worker))->toBe(['claimed' => false])
            ->and(Execution::execution($run)->claims)->toBe(1);
    } finally {
        $worker->stop();
    }
});

it('lets the durable Apply transition win its run-lock race against cancellation', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($fixture);
    $class = FinancialProcess::class;
    $worker = $class::worker($fixture, 'phase45_cancel_race', 'cancel', $run->id);
    try {
        DB::transaction(function () use ($fixture, $run, $class, $worker): void {
            expect(ApplyFixture::step($fixture, $run)->run->financialStage)->toBe(FinancialStage::Applying);
            $class::waitForLock($worker, 'phase45_cancel_race', 'reconciliation_runs');
        });
        expect($class::result($worker))->toBe('not_cancellable')
            ->and(Execution::execution($run)->revision)->toBe(1)
            ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCancelled->value)->count())->toBe(0);
        Execution::deliver(Execution::reserve($run));
        expect(Execution::execution($run)->state)->toBe(ExecutionState::Completed)
            ->and(DB::table('reconciliation_matches')->count())->toBe(1);
    } finally {
        $worker->stop();
    }
});

it('lets cancellation win against a waiting pre-Apply worker', function (?ProcessingStage $stage): void {
    $fixture = ApplyFixture::pair();
    $run = $fixture->admit();
    if ($stage === ProcessingStage::Search || $stage === ProcessingStage::Evaluate) {
        $fixture->asMember(function () use ($fixture, $run, $stage): void {
            $current = $run;
            while ($current->stage === RunStage::LoadingInputs) {
                $current = app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
            }
            $target = $stage === ProcessingStage::Search ? MatchingStage::Searching : MatchingStage::Evaluating;
            while ($current->matchingStage !== $target) {
                $current = app(AdvanceMatching::class)->execute($fixture->actor, $run->id);
            }
        });
    }
    $job = Execution::reserve($run);
    $token = $job->deliveryId;
    if ($stage !== null) {
        $claim = Execution::claim($fixture, $job);
        expect(app(ExecutionLifecycle::class)->page($claim)->stage)->toBe($stage);
        $token = $claim->token;
    }
    $before = Execution::execution($run)->progress;
    $worker = FinancialProcess::worker($fixture, 'phase45_preapply_cancel', $stage === null ? 'exec_claim' : 'exec_page', $run->id, requestId: $token);
    try {
        DB::transaction(function () use ($fixture, $run, $worker): void {
            $fixture->asMember(fn () => app(CancelReconciliation::class)->execute($fixture->actor, $run->id));
            FinancialProcess::waitForLock($worker, 'phase45_preapply_cancel', 'reconciliation_runs');
        });
        expect(FinancialProcess::result($worker))->toBe($stage === null ? ['claimed' => false] : 'claim_lost')
            ->and(Execution::execution($run)->state)->toBe(ExecutionState::Cancelled)
            ->and(Execution::execution($run)->revision)->toBe(2)
            ->and(Execution::execution($run)->progress)->toBe($before + 1)
            ->and(DB::table('reconciliation_matches')->count())->toBe(0)
            ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCancelled->value)->count())->toBe(1);
    } finally {
        $worker->stop();
    }
})->with([null, ProcessingStage::Load, ProcessingStage::Search, ProcessingStage::Evaluate]);

it('allows a leased run for another purpose through a contended Apply lock', function (): void {
    $fixture = ApplyFixture::pair();
    $contended = ApplyFixture::evaluated($fixture);
    $alternate = $fixture->asMember(function () use ($fixture): RunFixture {
        $configurations = app(ManageConfigurations::class);
        $purpose = ReconciliationPurpose::ProviderSettlement;
        $id = $configurations->createDraft($fixture->actor, 'Independent purpose', $purpose,
            $fixture->left->fixture->source->id, $purpose->leftRole(), $fixture->right->fixture->source->id, $purpose->rightRole(), true);
        $version = $configurations->publishAndActivate($fixture->actor, $id, new MatchingPolicy(8));

        return new RunFixture($fixture->left, $fixture->right, $fixture->actor, $fixture->organizationId, $id, $version->id);
    });
    $independent = ApplyFixture::evaluated($alternate);
    $contendedJob = Execution::reserve($contended);
    $independentJob = Execution::reserve($independent);
    $previousProgress = Execution::execution($contended)->progress;
    $worker = FinancialProcess::worker($fixture, 'phase45_purpose_wait', 'exec_run', $contended->id, requestId: $contendedJob->deliveryId);
    $other = FinancialProcess::worker($alternate, 'phase45_purpose_independent', 'exec_run', $independent->id, requestId: $independentJob->deliveryId);
    try {
        DB::transaction(function () use ($fixture, $contended, $independent, $previousProgress, $worker, $other): void {
            DB::table('reconciliation_purposes')->where('organization_id', $fixture->organizationId)
                ->where('purpose_code', $contended->purpose->value)->lock('for no key update')->first();
            FinancialProcess::waitForLock($worker, 'phase45_purpose_wait', 'reconciliation_purposes');
            $other->start();
            expect(FinancialProcess::result($other))->toBeTrue()
                ->and(Execution::execution($independent)->state)->toBe(ExecutionState::Completed)
                ->and(FinancialProcess::result($worker))->toBeTrue()
                ->and(Execution::execution($contended)->failure)->toBe(ExecutionFailure::LockContention)
                ->and(Execution::execution($contended)->progress)->toBe($previousProgress);
        });
        Execution::pendingDue($contended);
        Execution::deliver(Execution::reserve($contended));
        expect(Execution::execution($contended)->state)->toBe(ExecutionState::Completed)
            ->and(DB::table('reconciliation_purposes')->orderBy('purpose_code')->pluck('allocation_revision')->all())->toBe([1, 1])
            ->and(DB::table('reconciliation_match_participants')->count())->toBe(4);
    } finally {
        $worker->stop();
        $other->stop();
    }
});

it('preserves populated financial history and refuses rollback after a delivery has existed', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, ApplyFixture::evaluated($fixture)));
    $migration = require database_path('migrations/2026_12_12_001700_queue_reconciliation_runs.php');
    DB::transaction($migration->down(...));
    $digest = static function (): string {
        $facts = [];
        foreach (['reconciliation_runs', 'reconciliation_run_records', 'reconciliation_run_findings', 'reconciliation_matches',
            'reconciliation_match_participants', 'reconciliation_purposes', 'financial_transactions', 'transaction_observations', 'audit_events'] as $table) {
            $facts[$table] = DB::scalar("SELECT to_jsonb(array_agg(to_jsonb(t) ORDER BY to_jsonb(t))) FROM {$table} t");
        }

        return hash('sha256', serialize($facts));
    };
    $before = $digest();
    try {
        config(['database.connections.phase45_ddl_blocker' => config('database.connections.pgsql')]);
        $blocker = DB::connection('phase45_ddl_blocker');
        $blocker->beginTransaction();
        try {
            $blocker->statement('LOCK TABLE reconciliation_runs IN ACCESS EXCLUSIVE MODE');
            try {
                DB::transaction(function () use ($migration): void {
                    DB::statement("SET LOCAL lock_timeout = '250ms'");
                    $migration->up();
                });
                $this->fail('Execution migration unexpectedly acquired the blocked lock.');
            } catch (QueryException $error) {
                expect($error->errorInfo[0])->toBe('55P03');
            }
            expect(Schema::hasTable('reconciliation_run_executions'))->toBeFalse();
        } finally {
            $blocker->rollBack();
            DB::purge('phase45_ddl_blocker');
        }
        DB::transaction($migration->up(...));
        expect($digest())->toBe($before)
            ->and(Execution::execution($run)->state)->toBe(ExecutionState::Completed)
            ->and(Execution::execution($run)->actor_user_id)->toBe($fixture->actor->id);
    } finally {
        if (! Schema::hasTable('reconciliation_run_executions')) {
            DB::transaction($migration->up(...));
        }
    }

    $pending = $fixture->admit();
    Execution::reserve($pending);
    expect(fn () => DB::transaction($migration->down(...)))->toThrow(PDOException::class, 'retaining leased execution history')
        ->and(Schema::hasTable('reconciliation_run_executions'))->toBeTrue();
});
