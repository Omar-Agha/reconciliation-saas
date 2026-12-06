<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\DataSources\Models\DataSource;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Policy\SourceRole;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->organization = createTestOrganization($this->owner);
    $this->sources = DataSource::factory()->count(3)->for($this->organization)->create();
    $this->manage = app(ManageConfigurations::class);
    $this->tenant = app(TenantContext::class);
});

function phase41ConfigurationProcess(string $name, string $mode, User $actor, int $organizationId, int $first, int $second): Process
{
    return new Process([
        PHP_BINARY, base_path('tests/Fixtures/Reconciliation/configuration-process.php'),
        $name, $mode, (string) $actor->id, (string) $organizationId, (string) $first, (string) $second,
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test',
        'DB_URL' => '', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array'], timeout: 15);
}

function phase41WaitForLock(string $name, string $query): void
{
    $deadline = hrtime(true) + 8_000_000_000;
    do {
        DB::statement('SELECT pg_stat_clear_snapshot()');
        if (DB::table('pg_stat_activity')->where('application_name', $name)->where('wait_event_type', 'Lock')
            ->where('query', 'like', '%'.$query.'%')->exists()) {
            return;
        }
        usleep(20_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException('Contender did not wait for the expected PostgreSQL lock.');
}

function phase41ConfigurationResult(Process $process): mixed
{
    expect($process->wait())->toBe(0, $process->getErrorOutput().$process->getOutput());

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('serializes competing publications and coalesces identical submitted policies', function (): void {
    $this->tenant->runForMember($this->owner, $this->organization->id, function (): void {
        $id = $this->manage->createDraft(
            $this->owner, 'Collection', ReconciliationPurpose::OrderCollection,
            $this->sources[0]->id, SourceRole::Orders, $this->sources[1]->id, SourceRole::PaymentProvider, true,
        );
        $same = phase41ConfigurationProcess('phase41_same', 'publish', $this->owner, $this->organization->id, $id, 1);
        $next = phase41ConfigurationProcess('phase41_next', 'publish', $this->owner, $this->organization->id, $id, 2);
        try {
            DB::transaction(function () use ($id, $same): void {
                expect($this->manage->publishAndActivate($this->owner, $id, new MatchingPolicy(8, 1))->number)->toBe(1);
                $same->start();
                phase41WaitForLock('phase41_same', 'reconciliation_configurations');
            });
            expect(phase41ConfigurationResult($same))->toBe(1);
            DB::transaction(function () use ($id, $next): void {
                expect($this->manage->publishAndActivate($this->owner, $id, new MatchingPolicy(8, 3))->number)->toBe(2);
                $next->start();
                phase41WaitForLock('phase41_next', 'reconciliation_configurations');
            });
            expect(phase41ConfigurationResult($next))->toBe(3)
                ->and(DB::table('reconciliation_configuration_versions')->orderBy('version_number')->pluck('max_forward_days')->all())->toBe([1, 3, 2])
                ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationPolicyPublished->value)->count())->toBe(3);
        } finally {
            $same->stop();
            $next->stop();
        }
    });
});

it('provisions a purpose once when concurrent drafts reserve different pairs', function (): void {
    $contender = phase41ConfigurationProcess('phase41_purpose', 'draft', $this->owner, $this->organization->id, $this->sources[0]->id, $this->sources[2]->id);
    try {
        $first = DB::transaction(function () use ($contender): int {
            $first = $this->tenant->runForMember($this->owner, $this->organization->id, fn () => $this->manage->createDraft(
                $this->owner, 'First collection', ReconciliationPurpose::OrderCollection,
                $this->sources[0]->id, SourceRole::Orders, $this->sources[1]->id, SourceRole::PaymentProvider, true,
            ));
            $contender->start();
            phase41WaitForLock('phase41_purpose', 'reconciliation_purposes');

            return $first;
        });
        expect(phase41ConfigurationResult($contender))->not->toBe($first)
            ->and(DB::table('reconciliation_configurations')->count())->toBe(2)
            ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(0);
    } finally {
        $contender->stop();
    }
});

it('rechecks authority after a concurrent revocation or verification change', function (bool $revokeMembership): void {
    $id = $this->tenant->runForMember($this->owner, $this->organization->id, fn () => $this->manage->createDraft(
        $this->owner, 'Collection', ReconciliationPurpose::OrderCollection,
        $this->sources[0]->id, SourceRole::Orders, $this->sources[1]->id, SourceRole::PaymentProvider, true,
    ));
    $admin = User::factory()->create();
    $member = addTestMember($this->organization, $admin, OrganizationRole::Admin);
    $contender = phase41ConfigurationProcess('phase41_revocation', 'publish', $admin, $this->organization->id, $id, 0);
    try {
        DB::transaction(function () use ($contender, $member, $admin, $revokeMembership): void {
            if ($revokeMembership) {
                DB::table('organizations')->where('id', $this->organization->id)->lockForUpdate()->first();
                $member->delete();
            } else {
                DB::table('users')->where('id', $admin->id)->update(['email_verified_at' => null]);
            }
            $contender->start();
            phase41WaitForLock('phase41_revocation', $revokeMembership ? 'organizations' : 'users');
        });
        expect(phase41ConfigurationResult($contender))->toBe('denied')
            ->and(DB::table('reconciliation_configuration_versions')->count())->toBe(0);
    } finally {
        $contender->stop();
    }
})->with([true, false]);
