<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Reconciliation\Actions\ApplyReconciliation;
use App\Modules\Reconciliation\Actions\CancelReconciliation;
use App\Modules\Reconciliation\Actions\FinalizeReconciliation;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Financial\ApplyDisposition;
use App\Modules\Reconciliation\Financial\FinancialStage;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\FinancialResults;
use App\Modules\Reconciliation\Runs\ClaimHistory;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\RunFixture;

afterEach(function (): void {
    // Each test has its own freshly migrated schema in the guarded reconciliation_test database.
    // Remove synthetic financial facts before Laravel rehearses the production migration rollback.
    if (Schema::hasTable('reconciliation_matches')) {
        DB::statement('TRUNCATE reconciliation_purposes CASCADE');
    }
});

it('commits exact matches with one revision and two claims each and publishes exact historical totals', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare(<<<'CSV'
        2026-09-17,92233720368547758.07,USD,A,One,,,,,,C
        2026-09-17,92233720368547758.07,USD,B,Two,,,,,,C
        2026-09-17,25,JPY,C,Gap,,,,,,C

        CSV));
    $fixture->publish($fixture->right->prepare(<<<'CSV'
        2026-09-17,92233720368547758.07,USD,D,One,,,,,,C
        2026-09-17,92233720368547758.07,USD,E,Two,,,,,,C
        2026-09-17,12,JPY,F,Gap,,,,,,C

        CSV));
    $run = ApplyFixture::evaluated($fixture);
    $source = DB::table('financial_transactions')->orderBy('id')->get()->all();
    expect(ApplyFixture::step($fixture, $run)->run->financialStage)->toBe(FinancialStage::Applying);
    $result = ApplyFixture::step($fixture, $run);
    expect($result->run->acceptedCount)->toBe(2)
        ->and(array_column($result->decisions, 'disposition'))->toBe([ApplyDisposition::Accepted, ApplyDisposition::Accepted])
        ->and(DB::table('reconciliation_matches')->orderBy('opened_revision')->pluck('opened_revision')->all())->toBe([1, 2])
        ->and(DB::table('reconciliation_match_participants')->orderBy('opened_revision')->pluck('opened_revision')->all())->toBe([1, 1, 2, 2])
        ->and(DB::table('reconciliation_match_participants')->whereColumn('allocated_minor', '<>', 'primary_minor')->count())->toBe(0)
        ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(2)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationMatchAccepted->value)->count())->toBe(2)
        ->and(DB::table('financial_transactions')->orderBy('id')->get()->all())->toEqual($source);

    $claims = app(ClaimHistory::class);
    $ids = array_column($source, 'id');
    expect($claims->claimed($fixture->organizationId, ReconciliationPurpose::OrderCollection, 0, $ids))->toBe([])
        ->and($claims->claimed($fixture->organizationId, ReconciliationPurpose::OrderCollection, 1, array_slice($ids, 0, 3)))->toBe([$ids[0]])
        ->and(ApplyFixture::step($fixture, $run)->decisions)->toBe([]);
    $fixture->asMember(function () use ($fixture, $run): void {
        $reader = app(FinancialResults::class);
        expect($reader->report($fixture->actor, $run->id))->toBeNull()
            ->and($reader->outcomes($fixture->actor, $run->id, RunSide::Right)[0]->matchId)
            ->toBe($reader->outcomes($fixture->actor, $run->id, RunSide::Left)[0]->matchId);
    });

    expect(ApplyFixture::completed($fixture, $run)->financialStage)->toBe(FinancialStage::Completed)
        ->and(ApplyFixture::completed($fixture, $run)->financialStage)->toBe(FinancialStage::Completed);
    $fixture->asMember(function () use ($fixture, $run): void {
        $report = app(FinancialResults::class)->report($fixture->actor, $run->id);
        expect($report->run->acceptedCount)->toBe(2)
            ->and($report->outcomes['left:USD:2:accepted']['primary_minor'])->toBe('18446744073709551614')
            ->and($report->outcomes['left:JPY:0:discrepancy']['signed_delta_minor'])->toBe('-13')
            ->and($report->outcomes['right:JPY:0:discrepancy']['discrepancies'])->toBe(0)
            ->and($report->units[0]['unresolved_minor'])->toBe('25');
    });
    expect(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCompleted->value)->count())->toBe(1);
});

it('withholds newly held, rejected and reference-ambiguous proposals while preserving historical findings', function (): void {
    $fixture = ApplyFixture::pair(5);
    $run = ApplyFixture::evaluated($fixture);
    $staged = DB::table('reconciliation_run_findings')->orderBy('transaction_id')
        ->get(['transaction_id', 'search_state', 'degree', 'sample_ids', 'outcome'])->all();
    $fixture->publish($fixture->right->prepare(<<<'CSV'
        2026-09-17,6,USD,R1,K1,,,,,,C
        2026-09-17,5.001,USD,R2,K2,,,,,,C
        2026-09-17,5,USD,R3,Later,,,,,,C
        2026-09-17,5,USD,R4,K4,,New description,,,,C
        2026-09-17,5,USD,New,K5,,,,,,C

        CSV));
    $unlinked = DB::table('transaction_observations')->where('rejected_external_id', 'R2')->sole();
    expect($unlinked->financial_transaction_id)->toBeNull();

    ApplyFixture::step($fixture, $run);
    $result = ApplyFixture::step($fixture, $run);
    expect(array_column($result->decisions, 'disposition'))->toBe([
        ApplyDisposition::EligibilityChanged, ApplyDisposition::EligibilityChanged, ApplyDisposition::RequiredReferenceChanged,
        ApplyDisposition::Accepted, ApplyDisposition::Accepted,
    ])->and($result->run->acceptedCount)->toBe(2)->and($result->run->withheldCount)->toBe(3)
        ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(2)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(4)
        ->and(DB::table('reconciliation_run_findings')->orderBy('transaction_id')
            ->get(['transaction_id', 'search_state', 'degree', 'sample_ids', 'outcome'])->all())->toEqual($staged);

    ApplyFixture::completed($fixture, $run);
    $fixture->asMember(function () use ($fixture, $run, $unlinked): void {
        $reader = app(FinancialResults::class);
        $left = $reader->outcomes($fixture->actor, $run->id, RunSide::Left);
        $right = $reader->outcomes($fixture->actor, $run->id, RunSide::Right);
        expect(array_column($left, 'disposition'))->toBe(array_column($right, 'disposition'))
            ->and($right[0]->checkedEvidence['right']['hold_mask'])->toBe(1)
            ->and($right[1]->checkedEvidence['right']['rejection_id'])->toBe($unlinked->id)
            ->and($left[2]->checkedEvidence['right']['reference_state'])->toBe('ambiguous')
            ->and($left[2]->checkedEvidence['right']['other_reference_observation_id'])->not->toBeNull()
            ->and($left[2]->rightCheckedCutoff)->toBeGreaterThan($run->right['cutoff']);
    });

    $report = $fixture->asMember(fn () => app(FinancialResults::class)->report($fixture->actor, $run->id));
    $fixture->publish($fixture->left->prepare("2026-09-17,6,USD,L4,K4,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R5,ChangedAfterCommit,,,,,,C\n"));
    $fixture->asMember(function () use ($fixture, $run, $report): void {
        $reader = app(FinancialResults::class);
        [$one, $two] = $reader->decisions($fixture->actor, $run->id, current: true);
        expect($one->disputed())->toBeTrue()->and($one->requiredReferenceChanged())->toBeFalse()
            ->and($two->disputed())->toBeFalse()->and($two->requiredReferenceChanged())->toBeTrue()
            ->and($two->rightCurrentCutoff)->toBeGreaterThan($two->rightCheckedCutoff)
            ->and($reader->report($fixture->actor, $run->id))->toEqual($report);
    });
    expect(DB::table('reconciliation_match_participants')->whereNull('closed_revision')->count())->toBe(4);
});

it('withholds overlapping same-purpose proposals and keeps other purposes and historical replay independent', function (): void {
    $fixture = ApplyFixture::pair(2);
    $first = ApplyFixture::evaluated($fixture);
    $overlap = ApplyFixture::evaluated($fixture);
    $pinned = $fixture->admit();
    ApplyFixture::applied($fixture, $first);
    ApplyFixture::step($fixture, $overlap);
    $page = ApplyFixture::step($fixture, $overlap);
    expect(array_column($page->decisions, 'disposition'))->toBe([ApplyDisposition::AllocationUnavailable, ApplyDisposition::AllocationUnavailable])
        ->and($page->run->acceptedCount)->toBe(0)->and($page->run->withheldCount)->toBe(2)
        ->and(ApplyFixture::step($fixture, $overlap)->decisions)->toBe([])
        ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(2);
    $fixture->asMember(function () use ($fixture, $overlap): void {
        $outcome = app(FinancialResults::class)->outcomes($fixture->actor, $overlap->id, RunSide::Left)[0];
        expect($outcome->checkedEvidence['left']['competing_match_id'])->toBe(DB::table('reconciliation_matches')->min('id'))
            ->and($outcome->checkedEvidence['right']['competing_match_id'])->toBe($outcome->checkedEvidence['left']['competing_match_id']);
    });

    $past = ApplyFixture::evaluated($fixture, $pinned);
    $fresh = ApplyFixture::evaluated($fixture);
    expect($past->allocationRevision)->toBe(0)->and($fresh->allocationRevision)->toBe(2)
        ->and(DB::table('reconciliation_run_findings')->where('run_id', $past->id)->where('outcome', 'proposal')->count())->toBe(4)
        ->and(DB::table('reconciliation_run_findings')->where('run_id', $fresh->id)->where('outcome', 'already_reconciled')->count())->toBe(4);

    $other = $fixture->asMember(function () use ($fixture): RunFixture {
        $manage = app(ManageConfigurations::class);
        $purpose = ReconciliationPurpose::ProviderSettlement;
        $id = $manage->createDraft($fixture->actor, 'Independent purpose', $purpose, $fixture->left->fixture->source->id,
            $purpose->leftRole(), $fixture->right->fixture->source->id, $purpose->rightRole(), true);
        $version = $manage->publishAndActivate($fixture->actor, $id, new MatchingPolicy(8));

        return new RunFixture($fixture->left, $fixture->right, $fixture->actor, $fixture->organizationId, $id, $version->id);
    });
    expect(ApplyFixture::applied($other, ApplyFixture::evaluated($other))->acceptedCount)->toBe(2)
        ->and(DB::table('reconciliation_purposes')->orderBy('purpose_code')->pluck('allocation_revision')->all())->toBe([2, 2])
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(8);

    // An isolated rollback-only interval fixture tests the production history predicate.
    $id = DB::table('reconciliation_match_participants')->where('purpose_code', 'order_collection')
        ->where('opened_revision', 1)->where('side', 'left')->value('transaction_id');
    DB::beginTransaction();
    try {
        DB::statement('ALTER TABLE reconciliation_match_participants DISABLE TRIGGER reconciliation_claim_facts');
        DB::table('reconciliation_match_participants')->where('purpose_code', 'order_collection')
            ->where('opened_revision', 1)->update(['closed_revision' => 2]);
        $history = app(ClaimHistory::class);
        expect($history->claimed($fixture->organizationId, ReconciliationPurpose::OrderCollection, 1, [$id]))->toBe([$id])
            ->and($history->claimed($fixture->organizationId, ReconciliationPurpose::OrderCollection, 2, [$id]))->toBe([])
            ->and($history->claimed($fixture->organizationId, ReconciliationPurpose::ProviderSettlement, 2, [$id]))->toBe([$id]);
    } finally {
        DB::rollBack();
    }
});

it('keeps ambiguity, overflow and ineligible evidence unconsumed and finalizes entirely unresolved and empty runs', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $empty = ApplyFixture::evaluated($fixture);
    expect(ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, $empty))->financialStage)->toBe(FinancialStage::Completed);
    $fixture->asMember(fn () => expect(app(FinancialResults::class)->report($fixture->actor, $empty->id)->units)->toBe([]));

    $fixture->publish($fixture->left->prepare("2026-09-17,5,USD,A,Hot,,,,,,C\n2026-09-17,5,USD,B,Two,,,,,,C\n2026-09-17,5,USD,C,Missing,,,,,,C\n"));
    $right = "2026-09-17,5,USD,R1,Two,,,,,,C\n2026-09-17,5,USD,R2,Two,,,,,,C\n2026-09-17,5,USD,,Missing,,,,,,C\n";
    for ($i = 0; $i < 9; $i++) {
        $right .= "2026-09-17,5,USD,H{$i},Hot,,,,,,C\n";
    }
    $fixture->publish($fixture->right->prepare($right));
    $run = ApplyFixture::evaluated($fixture);
    expect(ApplyFixture::completed($fixture, ApplyFixture::applied($fixture, $run))->acceptedCount)->toBe(0)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(0);
    $fixture->asMember(function () use ($fixture, $run): void {
        $report = app(FinancialResults::class)->report($fixture->actor, $run->id);
        expect($report->outcomes['left:USD:2:search_incomplete']['records'])->toBe(1)
            ->and($report->outcomes['left:USD:2:ambiguous']['records'])->toBe(2)
            ->and($report->outcomes['right:USD:2:ineligible']['records'])->toBe(1);
    });
});

it('fences cancellation, premature Apply and Finalize, and separate member authority', function (): void {
    $fixture = ApplyFixture::pair();
    $early = $fixture->admit();
    expect(fn () => ApplyFixture::step($fixture, $early))->toThrow(LogicException::class)
        ->and(fn () => ApplyFixture::completed($fixture, $early))->toThrow(LogicException::class);
    $cancel = fn ($run) => $fixture->asMember(fn () => app(CancelReconciliation::class)
        ->execute($fixture->actor, $run->id));
    expect($cancel($early)->financialStage)->toBe(FinancialStage::Cancelled)
        ->and($cancel($early)->financialStage)->toBe(FinancialStage::Cancelled)
        ->and(fn () => ApplyFixture::step($fixture, $early))->toThrow(LogicException::class)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0);

    $run = ApplyFixture::evaluated($fixture);
    $viewer = User::factory()->create();
    addTestMember($fixture->left->fixture->source->organization, $viewer, OrganizationRole::Viewer);
    app(TenantContext::class)->runForMember($viewer, $fixture->organizationId, function () use ($viewer, $run): void {
        expect(fn () => app(ApplyReconciliation::class)->execute($viewer, $run->id))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => app(FinalizeReconciliation::class)->execute($viewer, $run->id))
            ->toThrow(AuthorizationException::class);
    });
    ApplyFixture::step($fixture, $run);
    expect(fn () => $cancel($run))->toThrow(LogicException::class)
        ->and(fn () => ApplyFixture::completed($fixture, $run))->toThrow(LogicException::class)
        ->and(DB::table('reconciliation_matches')->count())->toBe(0);
    ApplyFixture::applied($fixture, $run);
    expect(fn () => $cancel($run))->toThrow(LogicException::class)
        ->and(DB::table('reconciliation_matches')->count())->toBe(1);
});

it('rolls back each financial write boundary and resumes the same durable prefix', function (
    string $table, string $event, string $condition,
): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($fixture);
    ApplyFixture::step($fixture, $run);
    DB::unprepared(<<<SQL
        CREATE FUNCTION pg_temp.phase44_abort() RETURNS trigger LANGUAGE plpgsql AS
        \$\$ BEGIN RAISE EXCEPTION 'Phase 4.4 injected failure'; END; \$\$;
        CREATE TRIGGER phase44_abort AFTER {$event} ON {$table} FOR EACH ROW
            WHEN ({$condition}) EXECUTE FUNCTION pg_temp.phase44_abort();
        SQL);
    try {
        expect(fn () => ApplyFixture::step($fixture, $run))->toThrow(QueryException::class, 'Phase 4.4 injected failure')
            ->and(DB::table('reconciliation_matches')->count())->toBe(0)
            ->and(DB::table('reconciliation_match_participants')->count())->toBe(0)
            ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(0)
            ->and(DB::table('reconciliation_run_findings')->whereNotNull('apply_disposition')->count())->toBe(0)
            ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationMatchAccepted->value)->count())->toBe(0)
            ->and(DB::table('reconciliation_runs')->where('id', $run->id)->value('applied_left'))->toBe(0);
    } finally {
        DB::statement("DROP TRIGGER phase44_abort ON {$table}");
    }
    expect(ApplyFixture::step($fixture, $run)->run->acceptedCount)->toBe(1)
        ->and(ApplyFixture::step($fixture, $run)->decisions)->toBe([])
        ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(1)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationMatchAccepted->value)->count())->toBe(1);
})->with([
    ['reconciliation_matches', 'INSERT', 'true'],
    ['reconciliation_match_participants', 'INSERT', "NEW.side = 'right'"],
    ['reconciliation_purposes', 'UPDATE', 'NEW.allocation_revision > 0'],
    ['audit_events', 'INSERT', "NEW.action = 'reconciliation.match.accepted'"],
    ['reconciliation_run_findings', 'UPDATE', 'NEW.apply_disposition IS NOT NULL'],
    ['reconciliation_runs', 'UPDATE', 'NEW.applied_left > 0'],
]);

it('rejects direct malformed writes, incomplete claims and active claim collisions', function (): void {
    $fixture = ApplyFixture::pair();
    $first = ApplyFixture::evaluated($fixture);
    $second = ApplyFixture::evaluated($fixture);
    ApplyFixture::applied($fixture, $first);
    ApplyFixture::step($fixture, $second);
    $accepted = (array) DB::table('reconciliation_matches')->sole();
    $sourceClaim = (array) DB::table('reconciliation_match_participants')->where('side', 'left')->sole();
    $match = array_diff_key($accepted, array_flip(['id', 'delta_minor']));
    $match = array_replace($match, ['run_id' => $second->id, 'checked_revision' => 1, 'opened_revision' => 2]);
    $participant = array_replace($sourceClaim, ['run_id' => $second->id, 'opened_revision' => 2]);

    expect(fn () => DB::table('reconciliation_purposes')->update(['allocation_revision' => 2]))
        ->toThrow(QueryException::class, 'contiguous authoritative match page');
    foreach ([
        ['organization_id' => $fixture->organizationId + 999],
        ['run_id' => $first->id],
        ['purpose_code' => ReconciliationPurpose::ProviderSettlement->value],
        ['left_transaction_id' => $accepted['right_transaction_id']],
        ['right_transaction_id' => $accepted['left_transaction_id']],
        ['configuration_version_id' => $accepted['configuration_version_id'] + 999],
        ['currency_scale' => 3],
        ['right_minor' => 499],
    ] as $invalid) {
        expect(fn () => DB::table('reconciliation_matches')->insert(array_replace($match, $invalid)))
            ->toThrow(QueryException::class);
    }

    expect(fn () => DB::transaction(fn () => DB::table('reconciliation_matches')->insert($match)))
        ->toThrow(PDOException::class, 'requires both claims');
    foreach ([
        ['allocated_minor' => 0],
        ['allocated_minor' => 499],
        ['allocated_minor' => 501],
        ['currency_scale' => 3],
        ['currency_code' => 'EUR'],
        ['source_id' => $fixture->right->fixture->source->id],
        ['side' => 'right'],
        ['closed_revision' => 3],
    ] as $invalid) {
        expect(fn () => DB::transaction(function () use ($match, $participant, $invalid): void {
            $id = DB::table('reconciliation_matches')->insertGetId($match);
            DB::table('reconciliation_match_participants')->insert(array_replace($participant, ['match_id' => $id], $invalid));
        }))->toThrow(QueryException::class);
    }

    expect(fn () => DB::transaction(function () use ($match, $participant): void {
        $id = DB::table('reconciliation_matches')->insertGetId($match);
        DB::table('reconciliation_match_participants')->insert(array_replace($participant, ['match_id' => $id]));
    }))->toThrow(QueryException::class, 'reconciliation_one_active_claim')
        ->and(fn () => DB::table('reconciliation_matches')->update(['left_minor' => 1]))->toThrow(QueryException::class, 'immutable')
        ->and(fn () => DB::table('reconciliation_match_participants')->update(['closed_revision' => 2]))->toThrow(QueryException::class, 'immutable')
        ->and(fn () => DB::table('reconciliation_match_participants')->delete())->toThrow(QueryException::class, 'immutable')
        ->and(fn () => DB::table('audit_events')->where('action', AuditAction::ReconciliationMatchAccepted->value)->delete())
        ->toThrow(QueryException::class, 'immutable')
        ->and(DB::table('reconciliation_matches')->count())->toBe(1)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(2);

    $alreadyClaimedRun = ApplyFixture::evaluated($fixture);
    ApplyFixture::step($fixture, $alreadyClaimedRun);
    expect(fn () => DB::table('reconciliation_matches')->insert(array_replace($match, ['run_id' => $alreadyClaimedRun->id])))
        ->toThrow(QueryException::class, 'requires the exact staged proposal');
});

it('keeps finalization unpublished if its audit or final page fails and recovers exactly once', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::applied($fixture, ApplyFixture::evaluated($fixture));
    $finalize = fn () => $fixture->asMember(fn () => app(FinalizeReconciliation::class)
        ->execute($fixture->actor, $run->id));
    expect($finalize()->financialStage)->toBe(FinancialStage::Reporting);
    expect($finalize()->reportedLeft)->toBe(1);
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION pg_temp.phase44_abort_seal() RETURNS trigger LANGUAGE plpgsql AS
        $$ BEGIN RAISE EXCEPTION 'Phase 4.4 injected seal failure'; END; $$;
        CREATE TRIGGER phase44_abort_seal AFTER UPDATE ON reconciliation_runs FOR EACH ROW WHEN (NEW.financial_stage = 'completed')
        EXECUTE FUNCTION pg_temp.phase44_abort_seal();
        SQL);
    try {
        expect($finalize)->toThrow(QueryException::class, 'injected seal failure')
            ->and(DB::table('reconciliation_runs')->where('id', $run->id)->value('reported_right'))->toBe(0)
            ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCompleted->value)->count())->toBe(0);
        $fixture->asMember(fn () => expect(app(FinancialResults::class)->report($fixture->actor, $run->id))->toBeNull());
    } finally {
        DB::statement('DROP TRIGGER phase44_abort_seal ON reconciliation_runs');
    }
    expect($finalize()->financialStage)->toBe(FinancialStage::Completed)
        ->and($finalize()->financialStage)->toBe(FinancialStage::Completed)
        ->and(DB::table('audit_events')->where('action', AuditAction::ReconciliationRunCompleted->value)->count())->toBe(1);
});

it('migrates populated revision-zero history atomically and refuses a rollback after financial commit', function (): void {
    $fixture = ApplyFixture::pair();
    $run = ApplyFixture::evaluated($fixture);
    $migration = require database_path('migrations/2026_12_12_001600_commit_reconciliation_decisions.php');
    $execution = require database_path('migrations/2026_12_12_001700_queue_reconciliation_runs.php');
    $exceptions = require database_path('migrations/2026_12_16_002000_create_exception_investigation.php');
    DB::transaction($exceptions->down(...));
    DB::transaction($execution->down(...));
    DB::transaction($migration->down(...));
    $fingerprint = static function (): string {
        $data = [];
        foreach (['import_batches', 'import_rows', 'normalization_executions', 'financial_transactions',
            'transaction_observations', 'reconciliation_configurations', 'reconciliation_configuration_versions',
            'reconciliation_runs'] as $table) {
            $data[$table] = DB::table($table)->orderBy('id')->get()->all();
        }
        foreach (['reconciliation_run_records', 'reconciliation_run_findings'] as $table) {
            $data[$table] = DB::table($table)->orderBy('transaction_id')->get()->all();
        }

        return hash('sha256', serialize($data));
    };
    $before = $fingerprint();
    try {
        config(['database.connections.phase44_ddl_blocker' => config('database.connections.pgsql')]);
        $blocker = DB::connection('phase44_ddl_blocker');
        $blocker->beginTransaction();
        try {
            $blocker->statement('LOCK TABLE reconciliation_purposes IN ACCESS EXCLUSIVE MODE');
            try {
                DB::transaction(function () use ($migration): void {
                    DB::statement("SET LOCAL lock_timeout = '250ms'");
                    $migration->up();
                });
                $this->fail('Financial migration unexpectedly acquired the blocked lock.');
            } catch (QueryException $failure) {
                expect($failure->errorInfo[0])->toBe('55P03');
            }
            expect(Schema::hasTable('reconciliation_matches'))->toBeFalse();
        } finally {
            $blocker->rollBack();
            DB::purge('phase44_ddl_blocker');
        }
        DB::transaction($migration->up(...));
        DB::transaction($migration->down(...));
        expect($fingerprint())->toBe($before)
            ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(0);
    } finally {
        if (! Schema::hasTable('reconciliation_matches')) {
            DB::transaction($migration->up(...));
        }
    }

    DB::transaction($execution->up(...));
    ApplyFixture::applied($fixture, $run);
    DB::transaction($execution->down(...));
    try {
        expect(fn () => DB::transaction($migration->down(...)))->toThrow(QueryException::class, 'retaining financial history')
            ->and(DB::table('reconciliation_matches')->count())->toBe(1)
            ->and(DB::table('reconciliation_match_participants')->count())->toBe(2);
    } finally {
        DB::transaction($execution->up(...));
        DB::transaction($exceptions->up(...));
    }
});

it('records secondary current reasons on both endpoints while applying eligibility precedence', function (): void {
    $fixture = ApplyFixture::pair();
    $winner = ApplyFixture::evaluated($fixture);
    $later = ApplyFixture::evaluated($fixture);
    ApplyFixture::applied($fixture, $winner);
    $fixture->publish($fixture->left->prepare("2026-09-17,6,USD,L1,K1,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R1,Other,,,,,,C\n"));
    ApplyFixture::applied($fixture, $later);
    $fixture->asMember(function () use ($fixture, $later): void {
        $reader = app(FinancialResults::class);
        $left = $reader->outcomes($fixture->actor, $later->id, RunSide::Left)[0];
        $right = $reader->outcomes($fixture->actor, $later->id, RunSide::Right)[0];
        expect($left->disposition)->toBe(ApplyDisposition::EligibilityChanged)
            ->and($right->disposition)->toBe($left->disposition)
            ->and($left->checkedEvidence['left']['hold_mask'])->toBe(1)
            ->and($left->checkedEvidence['right']['reference_state'])->toBe('ambiguous')
            ->and($left->checkedEvidence['left']['competing_match_id'])->toBe(DB::table('reconciliation_matches')->min('id'))
            ->and($left->checkedEvidence['right']['competing_match_id'])->toBe($left->checkedEvidence['left']['competing_match_id']);
    });
    expect(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(1)
        ->and(DB::table('reconciliation_match_participants')->count())->toBe(2);
});
