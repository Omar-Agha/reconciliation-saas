<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Ingestion\Queries\PreparedImportQuery;
use App\Modules\Reconciliation\Actions\AdmitRun;
use App\Modules\Reconciliation\Financial\ApplyDisposition;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Normalization\CommitNormalization;
use App\Modules\Transactions\Normalization\NormalizationLifecycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\FinancialProcess;
use Tests\Fixtures\Reconciliation\RunFixture;
use Tests\Fixtures\Transactions\ExecutionFixture;

afterEach(function (): void {
    // The test database guard in Tests\TestCase applies before the destructive fixture cleanup.
    if (Schema::hasTable('reconciliation_matches')) {
        DB::statement('TRUNCATE reconciliation_purposes CASCADE');
    }
});

it('serializes competing processors on the exact next page and replays after a lost response', function (): void {
    $fixture = ApplyFixture::pair(40);
    $run = ApplyFixture::evaluated($fixture);
    ApplyFixture::step($fixture, $run);
    $worker = FinancialProcess::worker($fixture, 'phase44_same_run', 'apply', $run->id);
    try {
        DB::transaction(function () use ($fixture, $run, $worker): void {
            expect(ApplyFixture::step($fixture, $run)->run->appliedLeft)->toBe(32);
            FinancialProcess::waitForLock($worker, 'phase44_same_run', 'reconciliation_purposes');
        });
        expect(FinancialProcess::result($worker)['applied_left'])->toBe(40)
            ->and(ApplyFixture::step($fixture, $run)->decisions)->toBe([])
            ->and(DB::table('reconciliation_matches')->count())->toBe(40)
            ->and(DB::table('reconciliation_match_participants')->count())->toBe(80)
            ->and(DB::table('reconciliation_matches')->orderBy('opened_revision')->pluck('opened_revision')->all())->toBe(range(1, 40))
            ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationMatchAccepted->value)->count())->toBe(40);
    } finally {
        $worker->stop();
    }
});

it('serializes different runs for one purpose and applies current claims only after the writer commits', function (): void {
    $fixture = ApplyFixture::pair();
    $winner = ApplyFixture::evaluated($fixture);
    $contender = ApplyFixture::evaluated($fixture);
    ApplyFixture::step($fixture, $winner);
    ApplyFixture::step($fixture, $contender);
    $worker = FinancialProcess::worker($fixture, 'phase44_competing_runs', 'apply', $contender->id);
    try {
        DB::transaction(function () use ($fixture, $winner, $worker): void {
            expect(ApplyFixture::step($fixture, $winner)->run->acceptedCount)->toBe(1);
            FinancialProcess::waitForLock($worker, 'phase44_competing_runs', 'reconciliation_purposes');
        });
        expect(FinancialProcess::result($worker)['withheld_count'])->toBe(1)
            ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(1)
            ->and(DB::table('reconciliation_match_participants')->count())->toBe(2);
    } finally {
        $worker->stop();
    }
});

it('holds both publication locks through financial commit and projects a later production hold as disputed', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($fixture);
    ApplyFixture::step($fixture, $run);
    $pending = ExecutionFixture::start($fixture->left->prepare("2026-09-17,6,USD,L1,K1,,,,,,C\n"), $fixture->actor, true);
    app(TenantContext::class)->runForOrganization($fixture->organizationId, function () use ($fixture, $pending): void {
        $claim = app(NormalizationLifecycle::class)->claim($fixture->organizationId, $pending->id, 1);
        $page = app(PreparedImportQuery::class)->normalizationPage($claim);
        app(CommitNormalization::class)->page($claim, $page, hrtime(true) + 5_000_000_000);
    });
    $worker = FinancialProcess::worker($fixture, 'phase44_after_apply', 'publish', $pending->id);
    try {
        DB::transaction(function () use ($fixture, $run, $worker): void {
            expect(ApplyFixture::step($fixture, $run)->decisions[0]['disposition'])->toBe(ApplyDisposition::Accepted);
            FinancialProcess::waitForLock($worker, 'phase44_after_apply', 'data_sources');
        });
        expect(FinancialProcess::result($worker))->toBe('completed_with_issues');
        $fixture->asMember(function () use ($fixture, $run): void {
            $decision = app(FinancialResults::class)->decisions($fixture->actor, $run->id, current: true)[0];
            expect($decision->disputed())->toBeTrue()
                ->and($decision->leftCurrentCutoff)->toBeGreaterThan($decision->leftCheckedCutoff);
        });
    } finally {
        $worker->stop();
    }
});

it('waits for normalization and withholds on the fresh published cutoff', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($fixture);
    ApplyFixture::step($fixture, $run);
    $pending = ExecutionFixture::start($fixture->right->prepare("2026-09-17,6,USD,R1,K1,,,,,,C\n"), $fixture->actor, true);
    $worker = FinancialProcess::worker($fixture, 'phase44_before_apply', 'apply', $run->id);
    try {
        DB::transaction(function () use ($fixture, $pending, $worker): void {
            ExecutionFixture::deliver($fixture->organizationId, $pending->id);
            FinancialProcess::waitForLock($worker, 'phase44_before_apply', 'data_sources');
        });
        expect(FinancialProcess::result($worker)['withheld_count'])->toBe(1)
            ->and(DB::table('reconciliation_match_participants')->count())->toBe(0);
        $fixture->asMember(function () use ($fixture, $run): void {
            $outcome = app(FinancialResults::class)->outcomes($fixture->actor, $run->id, RunSide::Left)[0];
            expect($outcome->disposition)->toBe(ApplyDisposition::EligibilityChanged)
                ->and($outcome->rightCheckedCutoff)->toBeGreaterThan($run->right['cutoff']);
        });
    } finally {
        $worker->stop();
    }
});

it('fences the exact initiating member after authority waits', function (bool $revoke): void {
    $fixture = ApplyFixture::pair();
    $analyst = User::factory()->create();
    $membership = addTestMember($fixture->left->fixture->source->organization, $analyst, OrganizationRole::Analyst);
    $admitted = app(TenantContext::class)->runForMember($analyst, $fixture->organizationId,
        fn () => app(AdmitRun::class)->execute($analyst, $fixture->request()));
    $analystFixture = new RunFixture($fixture->left, $fixture->right, $analyst, $fixture->organizationId,
        $fixture->configurationId, $fixture->versionId);
    $run = ApplyFixture::evaluated($analystFixture, $admitted);
    ApplyFixture::step($analystFixture, $run);
    $worker = FinancialProcess::worker($fixture, 'phase44_authority', 'apply', $run->id, $analyst);
    try {
        DB::transaction(function () use ($fixture, $analyst, $membership, $worker, $revoke): void {
            if ($revoke) {
                DB::table('organizations')->where('id', $fixture->organizationId)->lockForUpdate()->first();
                $membership->delete();
            } else {
                DB::table('users')->where('id', $analyst->id)->update(['email_verified_at' => null]);
            }
            FinancialProcess::waitForLock($worker, 'phase44_authority', $revoke ? 'organizations' : 'users');
        });
        expect(FinancialProcess::result($worker))->toBe('denied')
            ->and(DB::table('reconciliation_runs')->where('id', $run->id)->value('applied_left'))->toBe(0)
            ->and(DB::table('reconciliation_matches')->count())->toBe(0)
            ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(0);
    } finally {
        $worker->stop();
    }
})->with([false, true]);

it('treats a purpose lock timeout as retryable execution with the previous checkpoint intact', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($fixture);
    ApplyFixture::step($fixture, $run);
    $worker = FinancialProcess::worker($fixture, 'phase44_lock_timeout', 'apply', $run->id);
    try {
        DB::transaction(function () use ($fixture, $worker): void {
            DB::table('reconciliation_purposes')->where('organization_id', $fixture->organizationId)->lockForUpdate()->first();
            FinancialProcess::waitForLock($worker, 'phase44_lock_timeout', 'reconciliation_purposes');
            expect(FinancialProcess::result($worker))->toBe('lock_timeout');
        });
        expect(DB::table('reconciliation_runs')->where('id', $run->id)->value('applied_left'))->toBe(0)
            ->and(DB::table('reconciliation_matches')->count())->toBe(0)
            ->and(ApplyFixture::step($fixture, $run)->run->acceptedCount)->toBe(1);
    } finally {
        $worker->stop();
    }
});
