<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\DataSources\Actions\ManageDataSources;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Runs\RunFailure;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Reconciliation\RunFixture;
use Tests\Fixtures\Transactions\ExecutionFixture;

function phase42Process(RunFixture $fixture, string $name, string $mode = 'admit', ?int $target = null, ?User $actor = null, ?string $uuid = null): Process
{
    return new Process([
        PHP_BINARY, base_path('tests/Fixtures/Reconciliation/run-process.php'),
        $name, $mode, (string) ($actor ?? $fixture->actor)->id, (string) $fixture->organizationId,
        (string) ($target ?? $fixture->configurationId), $uuid ?? (string) Str::uuid(),
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test',
        'DB_URL' => '', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array'], timeout: 15);
}

function phase42ObserveLock(Process $process, string $name, string $relation): void
{
    $process->start();
    $deadline = hrtime(true) + 8_000_000_000;
    do {
        DB::statement('SELECT pg_stat_clear_snapshot()');
        if (DB::table('pg_stat_activity')->where('application_name', $name)->where('wait_event_type', 'Lock')
            ->where('query', 'like', '%'.$relation.'%')->exists()) {
            return;
        }
        usleep(10_000);
    } while (hrtime(true) < $deadline && $process->isRunning());

    throw new RuntimeException('Contender did not wait for the expected PostgreSQL lock. '.$process->getErrorOutput().$process->getOutput());
}

function phase42Result(Process $process): mixed
{
    expect($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput());

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('coalesces independent concurrent submissions at the scoped UUID constraint and emits one audit', function (): void {
    $fixture = RunFixture::create();
    $request = $fixture->request();
    $worker = phase42Process($fixture, 'phase42_duplicate', uuid: $request->requestUuid);
    try {
        $id = DB::transaction(function () use ($fixture, $request, $worker): int {
            $run = $fixture->admit($request);
            phase42ObserveLock($worker, 'phase42_duplicate', 'insert into "reconciliation_runs"');

            return $run->id;
        });
        expect(phase42Result($worker)['id'])->toBe($id)
            ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunAdmitted->value)->count())->toBe(1);
    } finally {
        $worker->stop();
    }
});

it('captures both committed source cutoffs after waiting on real normalization publication', function (): void {
    $fixture = RunFixture::create();
    $left = $fixture->left->prepare("2026-09-17,1,USD,A,,,,,,,C\n");
    $right = $fixture->right->prepare("2026-09-17,2,USD,B,,,,,,,C\n", false);
    $leftExecution = ExecutionFixture::start($left, $fixture->actor, true);
    $rightExecution = ExecutionFixture::start($right, $fixture->actor);
    $reader = phase42Process($fixture, 'phase42_before_capture');
    try {
        DB::transaction(function () use ($fixture, $leftExecution, $rightExecution, $reader): void {
            ExecutionFixture::deliver($fixture->organizationId, $leftExecution->id);
            ExecutionFixture::deliver($fixture->organizationId, $rightExecution->id);
            expect(ExecutionFixture::auditCount('published', $leftExecution->id))->toBe(1)
                ->and(ExecutionFixture::auditCount('published', $rightExecution->id))->toBe(1);
            phase42ObserveLock($reader, 'phase42_before_capture', 'data_sources');
        });
        $result = phase42Result($reader);
        expect($result['left']['cutoff'])->toBe(1)->and($result['right']['cutoff'])->toBe(1);
    } finally {
        $reader->stop();
    }
});

it('holds the shared source lock through admission commit against the actual normalization publisher', function (): void {
    $fixture = RunFixture::create();
    $batch = $fixture->left->prepare("2026-09-17,1,USD,A,,,,,,,C\n");
    $pending = ExecutionFixture::start($batch, $fixture->actor, true);
    app(TenantContext::class)->runForOrganization($fixture->organizationId, function () use ($fixture, $pending): void {
        $claim = app(NormalizationLifecycle::class)->claim($fixture->organizationId, $pending->id, 1);
        $page = app(PreparedImportQuery::class)->normalizationPage($claim);
        app(CommitNormalization::class)->page($claim, $page, hrtime(true) + 5_000_000_000);
    });
    $writer = phase42Process($fixture, 'phase42_after_capture', 'publish', $pending->id);
    try {
        $old = DB::transaction(function () use ($fixture, $writer) {
            $run = $fixture->admit();
            phase42ObserveLock($writer, 'phase42_after_capture', 'data_sources');

            return $run;
        });
        expect(phase42Result($writer))->toBe('completed')
            ->and($old->left['cutoff'])->toBe(0)->and($fixture->admit()->left['cutoff'])->toBe(1)
            ->and($fixture->asMember(fn () => app(LoadRunInputs::class)->execute($fixture->actor, $old->id))->left['count'])->toBe(0);
    } finally {
        $writer->stop();
    }
});

it('reads the purpose revision after an independent exclusive writer commits', function (): void {
    $fixture = RunFixture::create();
    DB::statement('ALTER TABLE reconciliation_purposes DISABLE TRIGGER reconciliation_purpose_revision');
    $reader = phase42Process($fixture, 'phase42_purpose');
    try {
        DB::transaction(function () use ($fixture, $reader): void {
            DB::table('reconciliation_purposes')->where('organization_id', $fixture->organizationId)->update(['allocation_revision' => 3]);
            phase42ObserveLock($reader, 'phase42_purpose', 'reconciliation_purposes');
        });
        $run = phase42Result($reader);
        expect($run['revision'])->toBe(3)
            ->and($fixture->asMember(fn () => app(LoadRunInputs::class)->execute($fixture->actor, $run['id']))->failure)
            ->toBe(RunFailure::AvailabilityUnavailable);
    } finally {
        $reader->stop();
        DB::table('reconciliation_purposes')->where('organization_id', $fixture->organizationId)->update(['allocation_revision' => 0]);
        DB::statement('ALTER TABLE reconciliation_purposes ENABLE TRIGGER reconciliation_purpose_revision');
    }
});

it('reauthorizes and validates current state after archive or authority races', function (string $race, string $relation, mixed $verdict): void {
    $fixture = RunFixture::create();
    $admin = User::factory()->create();
    $membership = addTestMember($fixture->left->fixture->source->organization, $admin, OrganizationRole::Admin);
    $actor = in_array($race, ['membership', 'email'], true) ? $admin : $fixture->actor;
    $reader = phase42Process($fixture, 'phase42_authority', actor: $actor);
    try {
        DB::transaction(function () use ($fixture, $reader, $race, $relation, $membership, $admin): void {
            match ($race) {
                'configuration' => $fixture->asMember(fn () => app(ManageConfigurations::class)->archive($fixture->actor, $fixture->configurationId)),
                'source' => $fixture->asMember(fn () => app(ManageDataSources::class)->archive($fixture->actor, $fixture->right->fixture->source->id)),
                'membership' => (static function () use ($fixture, $membership): void {
                    DB::table('organizations')->where('id', $fixture->organizationId)->lockForUpdate()->first();
                    $membership->delete();
                })(),
                'email' => DB::table('users')->where('id', $admin->id)->update(['email_verified_at' => null]),
            };
            phase42ObserveLock($reader, 'phase42_authority', $relation);
        });
        expect(phase42Result($reader))->toBe($verdict)->and(DB::table('reconciliation_runs')->count())->toBe(0);
    } finally {
        $reader->stop();
    }
})->with([
    ['configuration', 'reconciliation_configurations', ['configuration']],
    ['source', 'organizations', ['sources']],
    ['membership', 'organizations', 'denied'],
    ['email', 'users', 'denied'],
]);
