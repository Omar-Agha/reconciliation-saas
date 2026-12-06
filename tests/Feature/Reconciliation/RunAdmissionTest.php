<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Reconciliation\Actions\AdmitRun;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Queries\SourcePublicationGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\Reconciliation\RunFixture;

it('admits empty sources with a pinned policy, preserves immutable intent and replays after archival', function (): void {
    $fixture = RunFixture::create(ReconciliationPurpose::ProviderSettlement);
    $request = $fixture->request(currency: 'USD');
    $run = $fixture->admit($request);
    expect($run->left['cutoff'])->toBe(0)->and($run->right['cutoff'])->toBe(0)
        ->and($run->right['through'])->toBe('2026-10-11')
        ->and($run->configurationVersionId)->toBe($fixture->versionId)
        ->and($run->allocationRevision)->toBe(0)->and($run->stage)->toBe(RunStage::LoadingInputs)
        ->and($run->initiatedRole)->toBe(OrganizationRole::Owner)
        ->and(DB::table('reconciliation_run_records')->count())->toBe(0);

    $fixture->asMember(function () use ($fixture, $request, $run): void {
        $manage = app(ManageConfigurations::class);
        $new = $manage->publishAndActivate($fixture->actor, $fixture->configurationId, new MatchingPolicy(8, 2));
        $newRun = $fixture->admit();
        expect($newRun->configurationVersionId)->toBe($new->id);
        $manage->archive($fixture->actor, $fixture->configurationId);
        $source = $fixture->right->fixture->source;
        $source->archive($fixture->actor);
        $source->save();

        $runs = app(Runs::class);
        expect($fixture->admit($request))->toEqual($run)
            ->and($runs->policyVersion($fixture->actor, $run->id)->policy->maxForwardDays)->toBe(0)
            ->and($runs->page($fixture->actor, limit: 1)[0]->id)->toBe($run->id)
            ->and(fn () => $fixture->admit())->toThrow(ValidationException::class)
            ->and(fn () => $fixture->admit($fixture->request($request->requestUuid, 'JPY')))
            ->toThrow(ValidationException::class, 'This request ID was already used');
        $load = app(LoadRunInputs::class);
        $left = $load->execute($fixture->actor, $run->id);
        expect($left->left['done'])->toBeTrue()->and($left->right['done'])->toBeFalse()
            ->and($left->stage)->toBe(RunStage::LoadingInputs);
        expect($load->execute($fixture->actor, $run->id)->stage)->toBe(RunStage::InputsLoaded)
            ->and($runs->inputs($fixture->actor, $run->id, RunSide::Right))->toBe([]);
    });

    $audit = DB::table('audit_events')->where('action', AuditAction::ReconciliationRunAdmitted->value)
        ->where('target_id', (string) $run->id)->sole();
    expect(json_decode($audit->metadata, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
        'left_cutoff' => 0, 'right_cutoff' => 0, 'allocation_revision' => 0, 'configuration_version_id' => $fixture->versionId,
    ]);
});

it('validates ranges and rejects forged pins before admission', function (): void {
    $base = ['configuration_id' => 9, 'left_from' => '2028-01-01', 'left_through' => '2028-12-31',
        'right_from' => '2026-10-10', 'right_through' => '2026-10-10', 'request_uuid' => (string) Str::uuid()];
    expect(RunRequest::fromInput($base)->leftThrough)->toBe('2028-12-31');
    foreach ([
        ['left_through' => '2029-01-01'],
        ['right_through' => '2026-10-09'],
        ['right_from' => '2026-02-29'],
        ['left_from' => '0000-01-01'],
        ['left_cutoff' => 10],
        ['configuration_version_id' => 5],
        ['allocation_revision' => 1],
        ['projection_edition' => 1],
    ] as $forged) {
        expect(fn () => RunRequest::fromInput([...$base, ...$forged]))->toThrow(ValidationException::class);
    }
});

it('requires current authority and exact scoped run identity and preserves the pins after access loss', function (): void {
    $fixture = RunFixture::create();
    $other = RunFixture::create();
    $viewer = User::factory()->create();
    $analyst = User::factory()->create();
    $analystMember = addTestMember($fixture->left->fixture->source->organization, $analyst, OrganizationRole::Analyst);
    addTestMember($fixture->left->fixture->source->organization, $viewer, OrganizationRole::Viewer);
    $platform = User::factory()->create(['is_platform_admin' => true]);
    $tenant = app(TenantContext::class);
    $admit = app(AdmitRun::class);
    $runs = app(Runs::class);
    $loader = app(LoadRunInputs::class);
    $request = $fixture->request();
    $run = $tenant->runForMember($analyst, $fixture->organizationId, fn () => $admit->execute($analyst, $request));

    $fixture->asMember(function () use ($fixture, $other, $request, $run, $loader): void {
        expect(fn () => $fixture->admit(new RunRequest($other->configurationId, '2026-09-17', '2026-09-17',
            '2026-09-17', '2026-09-17', null, $request->requestUuid)))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $fixture->admit($fixture->request(currency: 'ZZZ')))->toThrow(ValidationException::class)
            ->and(fn () => $loader->execute($fixture->actor, $run->id))->toThrow(AuthorizationException::class);
    });

    $tenant->runForMember($viewer, $fixture->organizationId, function () use ($admit, $loader, $runs, $viewer, $run, $request): void {
        expect($runs->find($viewer, $run->id))->toEqual($run)
            ->and($runs->inputs($viewer, $run->id, RunSide::Left))->toBe([])
            ->and(fn () => $admit->execute($viewer, $request))->toThrow(AuthorizationException::class)
            ->and(fn () => $loader->execute($viewer, $run->id))->toThrow(AuthorizationException::class);
    });

    expect(fn () => $tenant->runForMember($platform, $fixture->organizationId, fn () => $runs->find($platform, $run->id)))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $tenant->runForOrganization($fixture->organizationId, fn () => $loader->execute($analyst, $run->id)))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $other->asMember(fn () => $runs->find($other->actor, $run->id)))->toThrow(ModelNotFoundException::class);

    $tenant->runForMember($analyst, $fixture->organizationId, function () use ($admit, $analyst, $analystMember, $request, $run, $loader, $runs): void {
        $analystMember->role = OrganizationRole::Viewer;
        $analystMember->save();
        expect($runs->find($analyst, $run->id))->toEqual($run)
            ->and(fn () => $loader->execute($analyst, $run->id))->toThrow(AuthorizationException::class)
            ->and(fn () => $admit->execute($analyst, $request))->toThrow(AuthorizationException::class);
        $analystMember->delete();
        expect(fn () => $runs->find($analyst, $run->id))->toThrow(AuthorizationException::class);
    });
    expect($fixture->asMember(fn () => $runs->find($fixture->actor, $run->id)))->toEqual($run);
});

it('enforces immutable run pins and direct composite scope and rolls back an audit failure', function (): void {
    $fixture = RunFixture::create();
    $other = RunFixture::create();
    $run = $fixture->admit();
    $row = (array) DB::table('reconciliation_runs')->find($run->id);
    unset($row['id']);
    $row['request_uuid'] = (string) Str::uuid();
    foreach ([
        fn () => DB::table('reconciliation_runs')->where('id', $run->id)->update(['left_cutoff' => 100]),
        fn () => DB::table('reconciliation_runs')->where('id', $run->id)->update(['allocation_revision' => 1]),
        fn () => DB::table('reconciliation_runs')->where('id', $run->id)->update(['right_through' => '2026-09-18']),
        fn () => DB::table('reconciliation_runs')->where('id', $run->id)->delete(),
        fn () => DB::table('reconciliation_runs')->insert([...$row, 'right_source_id' => $other->right->fixture->source->id]),
        fn () => DB::table('reconciliation_runs')->insert([...$row, 'configuration_version_id' => $other->versionId]),
        fn () => DB::table('reconciliation_runs')->insert([...$row, 'right_source_id' => $fixture->left->fixture->source->id]),
    ] as $invalid) {
        expect($invalid)->toThrow(QueryException::class);
    }

    DB::statement("ALTER TABLE audit_events ADD CONSTRAINT phase42_audit_failure CHECK (action <> 'reconciliation.run.admitted') NOT VALID");
    expect(fn () => $fixture->admit())->toThrow(QueryException::class)
        ->and(DB::table('reconciliation_runs')->count())->toBe(1);
});

it('requires a current scoped member and a READ COMMITTED PostgreSQL transaction to lock distinct sources', function (): void {
    $fixture = RunFixture::create();
    $other = RunFixture::create();
    $fixture->asMember(function () use ($fixture, $other): void {
        $guard = app(SourcePublicationGuard::class);
        $a = $fixture->left->fixture->source->id;
        $b = $fixture->right->fixture->source->id;
        expect(fn () => $guard->lockPair($fixture->actor, $a, $b))->toThrow(LogicException::class);
        DB::transaction(function () use ($guard, $fixture, $other, $a): void {
            expect(fn () => $guard->lockPair($fixture->actor, $a, $a))->toThrow(InvalidArgumentException::class)
                ->and(fn () => $guard->lockPair($fixture->actor, $a, $other->right->fixture->source->id))->toThrow(AuthorizationException::class);
        });
        DB::transaction(function () use ($guard, $fixture, $a, $b): void {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            expect(fn () => $guard->lockPair($fixture->actor, $a, $b))->toThrow(LogicException::class);
        });
    });
});
