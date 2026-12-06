<?php

declare(strict_types=1);

use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Actions\RetryNormalization;
use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\NormalizationStatus;
use App\Modules\Transactions\Jobs\NormalizePreparedImport;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationAuthority;
use App\Modules\Transactions\Normalization\NormalizationClaimLost;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use App\Modules\Transactions\Normalization\NormalizationStorageException;
use App\Modules\Transactions\Queries\PublishedTransactions;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Transactions\ExecutionFixture as Execution;
use Tests\Fixtures\Transactions\PersistenceFixture;

beforeEach(fn () => Bus::fake([NormalizePreparedImport::class]));

function normalizationProcess(string $mode, string $name, int $first = 0, int $second = 0, int $revision = 1): Process
{
    return new Process([
        PHP_BINARY, base_path('tests/Fixtures/Transactions/normalization-process.php'),
        $mode, $name, (string) $first, (string) $second, (string) $revision,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test',
        'DB_URL' => '', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array'], timeout: 15);
}

function normalizationWaitForLock(string $name): void
{
    $deadline = hrtime(true) + 8_000_000_000;
    do {
        DB::statement('SELECT pg_stat_clear_snapshot()');
        if (DB::table('pg_stat_activity')->where('application_name', $name)->where('wait_event_type', 'Lock')->exists()) {
            return;
        }
        usleep(20_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException('Contender did not wait for its PostgreSQL lock.');
}

function normalizationProcessResult(Process $process): mixed
{
    expect($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput());

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('schedules independent normalization sweeps with room for both retry backoffs', function (): void {
    $this->artisan('schedule:list')->assertSuccessful();

    $events = collect(app(Schedule::class)->events());
    $normalization = $events->sole(fn (Event $event): bool => str_contains($event->command ?? '', 'transactions:normalize-pending'));
    $ingestion = $events->filter(fn (Event $event): bool => str_contains($event->command ?? '', 'ingestion:')
        && str_contains($event->command ?? '', '-pending'));

    expect($normalization->repeatSeconds)->toBe(10)
        ->and($normalization->runInBackground)->toBeTrue()
        ->and($normalization->withoutOverlapping)->toBeFalse()
        ->and($ingestion)->toHaveCount(3)
        ->and($ingestion->pluck('repeatSeconds')->all())->toBe([null, null, null]);
});

it('bounds a blocked due scan and can dispatch on the next sweep', function (): void {
    $fixture = PersistenceFixture::create(false);
    $request = Execution::start($fixture->prepare('blocked-scan', stable: false), $fixture->actor);
    Execution::makeDue($request->id);
    $deadline = Execution::execution($request->id)->next_dispatch_at;

    config(['database.connections.normalization_scan_lock' => config('database.connections.pgsql')]);
    $lock = DB::connection('normalization_scan_lock');
    $lock->beginTransaction();
    try {
        $lock->statement('LOCK TABLE normalization_executions IN ACCESS EXCLUSIVE MODE');
        $this->artisan('transactions:normalize-pending')->expectsOutput('Could not read due normalization work.')->assertFailed();
    } finally {
        $lock->rollBack();
        DB::purge('normalization_scan_lock');
    }

    expect(Execution::execution($request->id)->next_dispatch_at)->toEqual($deadline);
    Bus::assertDispatchedTimes(NormalizePreparedImport::class, 1);
    $this->artisan('transactions:normalize-pending')->assertSuccessful();
    $this->artisan('transactions:normalize-pending')->assertSuccessful();
    expect(Execution::execution($request->id)->next_dispatch_at->greaterThan($deadline))->toBeTrue();
    Bus::assertDispatchedTimes(NormalizePreparedImport::class, 2);
});

it('serializes competing admissions under real tenant locks while another tenant admits', function (): void {
    $fixture = PersistenceFixture::create(false);
    $other = PersistenceFixture::create(false);
    $a = $fixture->prepare('concurrent-a', stable: false);
    $b = $fixture->prepare('concurrent-b', stable: false);
    $c = $other->prepare('concurrent-c', stable: false);
    $one = normalizationProcess('start', 'phase34_start_one', $a->id, $fixture->actor->id);
    $duplicate = normalizationProcess('start', 'phase34_start_duplicate', $a->id, $fixture->actor->id);
    $next = normalizationProcess('start', 'phase34_start_next', $b->id, $fixture->actor->id);
    $independent = normalizationProcess('start', 'phase34_start_independent', $c->id, $other->actor->id);
    try {
        DB::transaction(function () use ($a, $one, $duplicate, $next, $independent): void {
            DB::table('organizations')->where('id', $a->organization_id)->lockForUpdate()->first();
            foreach ([$one, $duplicate, $next, $independent] as $process) {
                $process->start();
            }
            normalizationWaitForLock('phase34_start_one');
            normalizationWaitForLock('phase34_start_duplicate');
            normalizationWaitForLock('phase34_start_next');
            expect(normalizationProcessResult($independent)['sequence'])->toBe(1);
        });
        $first = normalizationProcessResult($one);
        $same = normalizationProcessResult($duplicate);
        $second = normalizationProcessResult($next);
        expect($same['id'])->toBe($first['id'])
            ->and([$first['sequence'], $second['sequence']])->toEqualCanonicalizing([1, 2])
            ->and(Execution::auditCount('requested', $first['id']))->toBe(1);
        [$head, $follower] = $first['sequence'] === 1 ? [$first, $second] : [$second, $first];
        Execution::deliver($a->organization_id, $follower['id']);
        expect(Execution::execution($follower['id'])->status)->toBe(NormalizationStatus::Pending);
        $claimA = normalizationProcess('claim', 'phase34_claim_a', $a->organization_id, $head['id']);
        $claimB = normalizationProcess('claim', 'phase34_claim_b', $a->organization_id, $head['id']);
        $claimA->start();
        $claimB->start();
        expect([normalizationProcessResult($claimA), normalizationProcessResult($claimB)])->toEqualCanonicalizing([false, true]);
    } finally {
        foreach ([$one, $duplicate, $next, $independent] as $process) {
            $process->stop();
        }
    }
});

it('lets independent sources proceed and rolls back a held page whose lease expires before commit', function (): void {
    $fixture = PersistenceFixture::create(false);
    $other = PersistenceFixture::create(false, $fixture);
    $a = $fixture->prepare('lease-a', stable: false);
    $b = $other->prepare('lease-b', stable: false);
    $head = Execution::start($a, $fixture->actor);
    $independent = Execution::start($b, $other->actor);
    $org = $a->organization_id;
    $worker = app(NormalizationLifecycle::class);
    $reader = app(PreparedImportQuery::class);
    $commit = app(CommitNormalization::class);
    app(TenantContext::class)->runForOrganization($org, function () use ($org, $head, $independent, $worker, $reader, $commit): void {
        $claim = $worker->claim($org, $head->id, 1);
        DB::table('normalization_executions')->where('id', $head->id)
            ->update(['lease_until' => DB::raw("clock_timestamp() + interval '2 seconds'")]);
        $page = $reader->normalizationPage($claim);
        try {
            app(NormalizationAuthority::class)->transaction(function () use ($claim, $page, $org, $independent, $commit): void {
                $commit->page($claim, $page, hrtime(true) + 8_000_000_000);
                $parallel = normalizationProcess('deliver', 'phase34_independent_worker', $org, $independent->id);
                $parallel->start();
                expect(normalizationProcessResult($parallel))->toBeNull();
                DB::statement('SELECT pg_sleep(2)');
            });
            throw new RuntimeException('Expired writer committed its page.');
        } catch (NormalizationStorageException $failure) {
            expect($failure->sqlState)->toBe('P3401');
        }
        expect(Execution::execution($head->id)->last_source_position)->toBe(0)
            ->and(Execution::execution($independent->id)->status)->toBe(NormalizationStatus::Completed)
            ->and(DB::table('financial_transactions')->where('created_in_execution_id', $head->id)->count())->toBe(0)
            ->and(fn () => $reader->normalizationPage($claim))->toThrow(NormalizationClaimLost::class);
        Execution::makeDue($head->id);
        expect($worker->recoverOrDispatch($org, $head->id, 1))->toBeTrue()
            ->and(Execution::execution($head->id)->consecutive_failures)->toBe(1);
        Execution::deliver($org, $head->id);
        expect(Execution::execution($head->id)->status)->toBe(NormalizationStatus::Pending);
        Execution::makeDue($head->id);
        $replacement = $worker->claim($org, $head->id, 1);
        expect($replacement->token)->not->toBe($claim->token)
            ->and(fn () => $commit->page($claim, $page, hrtime(true) + 8_000_000_000))->toThrow(NormalizationClaimLost::class);
        $newPage = $reader->normalizationPage($replacement);
        $replacement = $commit->page($replacement, $newPage, hrtime(true) + 8_000_000_000);
        $duplicated = normalizationProcess('deliver', 'phase34_duplicate_publication', $org, $head->id);
        $duplicated->start();
        $commit->publish($replacement);
        expect(normalizationProcessResult($duplicated))->toBeNull()
            ->and(Execution::auditCount('published', $head->id))->toBe(1)
            ->and(DB::table('transaction_observations')->where('normalization_execution_id', $head->id)->count())->toBe(1);
    });
});

it('reserves one delivery across simultaneous schedulers', function (): void {
    $fixture = PersistenceFixture::create(false);
    $batch = $fixture->prepare('sweep', stable: false);
    $request = Execution::start($batch, $fixture->actor);
    Execution::makeDue($request->id);
    $a = normalizationProcess('sweep', 'phase34_sweep_a');
    $b = normalizationProcess('sweep', 'phase34_sweep_b');
    $a->start();
    $b->start();
    expect(normalizationProcessResult($a) + normalizationProcessResult($b))->toBe(1)
        ->and(Execution::execution($request->id)->status)->toBe(NormalizationStatus::Pending);
    Execution::deliver($batch->organization_id, $request->id);
    expect(Execution::auditCount('published', $request->id))->toBe(1);
});

it('rolls back a retryable second page, blocks followers on exhaustion and resumes committed progress on manual retry', function (): void {
    $fixture = PersistenceFixture::create(false);
    $other = PersistenceFixture::create(false);
    $head = $fixture->prepare('sql-head', 35, false);
    $follower = $fixture->prepare('sql-follower', stable: false);
    $unrelated = $other->prepare('sql-independent', stable: false);
    $first = Execution::start($head, $fixture->actor);
    $later = Execution::start($follower, $fixture->actor);
    $otherRequest = Execution::start($unrelated, $other->actor);

    $fault = PersistenceFixture::row($head, 33);
    DB::unprepared(<<<SQL
        CREATE FUNCTION phase34_page_retry() RETURNS trigger LANGUAGE plpgsql AS \$\$
        BEGIN
            IF NEW.import_row_id = $fault THEN
                RAISE EXCEPTION 'synthetic serialization failure' USING ERRCODE = '40001';
            END IF;
            RETURN NEW;
        END;
        \$\$;
        CREATE TRIGGER phase34_page_retry BEFORE INSERT ON transaction_observations
            FOR EACH ROW EXECUTE FUNCTION phase34_page_retry();
        SQL);
    try {
        Execution::deliver($head->organization_id, $first->id);
        expect(Execution::execution($first->id)->outcomeCounts()['materialized_count'])->toBe(32)
            ->and(Execution::execution($first->id)->last_source_position)->toBe(33)
            ->and(Execution::execution($first->id)->consecutive_failures)->toBe(1)
            ->and(DB::table('financial_transactions')->where('created_in_execution_id', $first->id)->count())->toBe(32)
            ->and(app(PublishedTransactions::class)->page($head->organization_id))->toHaveCount(0);
        Execution::deliver($head->organization_id, $first->id);
        expect(Execution::execution($first->id)->consecutive_failures)->toBe(1);
        for ($i = 0; $i < 2; $i++) {
            Execution::makeDue($first->id);
            Execution::deliver($head->organization_id, $first->id);
        }
    } finally {
        DB::unprepared('DROP TRIGGER phase34_page_retry ON transaction_observations; DROP FUNCTION phase34_page_retry()');
    }

    expect(Execution::execution($first->id)->failure_code)->toBe(NormalizationFailure::RetryExhausted);
    Execution::deliver($head->organization_id, $later->id);
    Execution::deliver($unrelated->organization_id, $otherRequest->id);
    expect(Execution::execution($later->id)->status)->toBe(NormalizationStatus::Pending)
        ->and(Execution::execution($otherRequest->id)->status)->toBe(NormalizationStatus::Completed);
    $retry = app(TenantContext::class)->runForMember($fixture->actor, $head->organization_id,
        fn () => app(RetryNormalization::class)->execute($fixture->actor, $head->data_source_id, $first->id));
    $oldDelivery = normalizationProcess('deliver', 'phase34_old_revision', $head->organization_id, $first->id, 1);
    $oldDelivery->start();
    Execution::deliver($head->organization_id, $first->id, $retry->workRevision);
    expect(normalizationProcessResult($oldDelivery))->toBeNull();
    Execution::deliver($head->organization_id, $later->id);
    expect(Execution::execution($first->id)->materialized_count)->toBe(35)
        ->and(Execution::execution($later->id)->status)->toBe(NormalizationStatus::Completed)
        ->and(Execution::auditCount('published', $first->id))->toBe(1)
        ->and(DB::table('financial_transactions')->count())->toBe(37)
        ->and(DB::table('transaction_observations')->count())->toBe(37);
});

it('allows a member admission waiting on the worker organization lock to follow the same source head', function (): void {
    $fixture = PersistenceFixture::create(false);
    $first = $fixture->prepare('member-wait-head', stable: false);
    $later = $fixture->prepare('member-wait-follower', stable: false);
    $head = Execution::start($first, $fixture->actor);
    $member = normalizationProcess('start', 'phase34_waiting_member', $later->id, $fixture->actor->id);

    try {
        app(TenantContext::class)->runForOrganization($first->organization_id, function () use ($first, $head, $member): void {
            $claim = app(NormalizationLifecycle::class)->claim($first->organization_id, $head->id, 1);
            $page = app(PreparedImportQuery::class)->normalizationPage($claim);
            $claim = DB::transaction(function () use ($claim, $page, $member) {
                $next = app(CommitNormalization::class)->page($claim, $page, hrtime(true) + 10_000_000_000);
                $member->start();
                normalizationWaitForLock('phase34_waiting_member');

                return $next;
            });
            $follower = normalizationProcessResult($member);
            expect($follower['sequence'])->toBe(2);
            Execution::deliver($first->organization_id, $follower['id']);
            expect(Execution::execution($follower['id'])->status)->toBe(NormalizationStatus::Pending);
            app(CommitNormalization::class)->publish($claim);
            Execution::deliver($first->organization_id, $follower['id']);
            expect(Execution::execution($follower['id'])->status)->toBe(NormalizationStatus::Completed);
        });
    } finally {
        $member->stop();
    }
});
