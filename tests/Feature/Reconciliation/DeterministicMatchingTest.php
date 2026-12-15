<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Reconciliation\Actions\AdmitRun;
use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Actions\ManageConfigurations;
use App\Modules\Reconciliation\Matching\CompetitorBlocker;
use App\Modules\Reconciliation\Matching\FindingOutcome as Outcome;
use App\Modules\Reconciliation\Matching\SearchState;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\HistoricalAvailability;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunRequest;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Tenancy\Enums\OrganizationRole;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Transactions\Money\CurrencyCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\RunFixture;
use Tests\Fixtures\Transactions\PersistenceFixture;

function phase43Load(RunFixture $fixture, ?RunRequest $request = null): RunDetails
{
    $run = $fixture->admit($request);

    return $fixture->asMember(function () use ($fixture, $run): RunDetails {
        $current = $run;
        while ($current->stage === RunStage::LoadingInputs) {
            $current = app(LoadRunInputs::class)->execute($fixture->actor, $current->id);
        }
        expect($current->stage)->toBe(RunStage::InputsLoaded);

        return $current;
    });
}

function phase43Evaluate(RunFixture $fixture, RunDetails $run): RunDetails
{
    return $fixture->asMember(function () use ($fixture, $run): RunDetails {
        $current = $run;
        while ($current->matchingStage !== MatchingStage::Evaluated) {
            $current = app(AdvanceMatching::class)->execute($fixture->actor, $current->id);
        }

        return $current;
    });
}

function phase43Findings(RunFixture $fixture, int $id, RunSide $side): array
{
    return $fixture->asMember(fn () => app(Runs::class)->findings($fixture->actor, $id, $side, limit: 128));
}

it('stages only exact reciprocal proposals and records a large integer discrepancy once', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare(<<<'CSV'
        2026-09-17,90071992547409.93,USD,l1,Exact,,,,,,C
        2026-09-17,90071992547409.93,USD,l2,Different,,,,,,C
        2026-09-17,10,USD,l3,,,,,,,C
        2026-09-17,10,USD,l4,000a,,,,,,C
        2026-09-17,10,USD,l5,Units,,,,,,C
        2026-09-17,10,USD,l6,Directions,,,,,,C
        2026-09-17,10,USD,l7,Dates,,,,,,C
        2026-09-17,10,USD,l8," 01é ",,,,,,C
        2026-09-17,0,USD,l9,Zero,,,,,,C

        CSV));
    $fixture->publish($fixture->right->prepare(<<<'CSV'
        2026-09-17,90071992547409.93,USD,r1,Exact,,,,,,C
        2026-09-17,90071992547409.92,USD,r2,Different,,,,,,C
        2026-09-17,10,USD,r3,Other,,,,,,C
        2026-09-17,10,USD,r4,000A,,,,,,C
        2026-09-17,10,JPY,r5,Units,,,,,,C
        2026-09-17,-10,USD,r6,Directions,,,,,,D
        2026-09-18,10,USD,r7,Dates,,,,,,C
        2026-09-17,10,USD,r8," 01é ",,,,,,C
        2026-09-17,10,USD,r9,Zero,,,,,,C

        CSV));
    $run = phase43Evaluate($fixture, phase43Load($fixture));
    $left = phase43Findings($fixture, $run->id, RunSide::Left);
    $right = phase43Findings($fixture, $run->id, RunSide::Right);
    expect(array_column($left, 'outcome'))->toBe([
        Outcome::Proposal, Outcome::Discrepancy, Outcome::Unmatched, Outcome::Unmatched, Outcome::Unmatched,
        Outcome::Unmatched, Outcome::Unmatched, Outcome::Proposal, Outcome::Ineligible,
    ])->and($left[1]->deltaMinor)->toBe('-1')
        ->and($right[1]->outcome)->toBe(Outcome::Discrepancy)->and($right[1]->deltaMinor)->toBeNull()
        ->and($left[2]->referenceMissing)->toBeTrue()
        ->and($left[0]->proof->sole())->toBe($right[0]->transactionId)
        ->and($right[0]->proof->sole())->toBe($left[0]->transactionId)
        ->and(DB::table('reconciliation_purposes')->sole()->allocation_revision)->toBe(0);
});

it('counts structural mismatches and propagates overflow from either side without tie breaking', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $left = "2026-09-17,100,USD,L1,NineRight,,,,,,C\n2026-09-17,100,USD,L2,EightRight,,,,,,C\n2026-09-17,100,USD,L3,Mixed,,,,,,C\n";
    $right = "2026-09-17,100,USD,R1,NineLeft,,,,,,C\n2026-09-17,100,USD,R2,Mixed,,,,,,C\n2026-09-17,99,USD,R3,Mixed,,,,,,C\n";
    for ($i = 1; $i <= 9; $i++) {
        $left .= "2026-09-17,100,USD,NL{$i},NineLeft,,,,,,C\n";
        $right .= "2026-09-17,100,USD,NR{$i},NineRight,,,,,,C\n";
        if ($i < 9) {
            $right .= "2026-09-17,100,USD,ER{$i},EightRight,,,,,,C\n";
        }
    }
    $fixture->publish($fixture->left->prepare($left));
    $fixture->publish($fixture->right->prepare($right));
    $run = phase43Evaluate($fixture, phase43Load($fixture));
    $left = phase43Findings($fixture, $run->id, RunSide::Left);
    $right = phase43Findings($fixture, $run->id, RunSide::Right);
    expect($left[0]->proof->state)->toBe(SearchState::Overflow)
        ->and($left[0]->proof->samples)->toHaveCount(3)->and($left[0]->outcome)->toBe(Outcome::SearchIncomplete)
        ->and($left[1]->proof->degree)->toBe(8)->and($left[1]->outcome)->toBe(Outcome::Ambiguous)
        ->and($left[2]->proof->degree)->toBe(2)->and($left[2]->outcome)->toBe(Outcome::Ambiguous)
        ->and($right[0]->proof->state)->toBe(SearchState::Overflow)
        ->and($left[3]->proof->degree)->toBe(1)->and($left[3]->reciprocalIncomplete)->toBeTrue()
        ->and($right[3]->proof->degree)->toBe(1)->and($right[3]->reciprocalIncomplete)->toBeTrue();
});

it('retains held and row-identity competition and the third accepted value of an ambiguous history', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare(<<<'CSV'
        2026-09-17,10,USD,L1,Held,,,,,,C
        2026-09-17,10,USD,L2,Row,,,,,,C
        2026-09-17,10,USD,L3,Zthird,,,,,,C
        2026-09-17,10,USD,L4,Conflict,,,,,,C

        CSV));
    $fixture->publish($fixture->right->prepare(<<<'CSV'
        2026-09-17,10,USD,R1,Held,,,,,,C
        2026-09-17,10,USD,H,Held,,,,,,C
        2026-09-17,10,USD,R2,Row,,,,,,C
        2026-09-17,10,USD,,Row,,,,,,C
        2026-09-17,10,USD,R3,Zthird,,,,,,C
        2026-09-17,10,USD,M,Afirst,,,,,,C
        2026-09-17,10,USD,R4,Conflict,,,,,,C
        2026-09-17,10,USD,C,Conflict,,,,,,C

        CSV));
    $fixture->publish($fixture->right->prepare("2026-09-17,10.001,USD,H,Held,,,,,,C\n2026-09-17,10,USD,M,Bsecond,,,,,,C\n2026-09-17,11,USD,C,Conflict,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,10,USD,M,Zthird,,,,,,C\n"));
    $run = phase43Evaluate($fixture, phase43Load($fixture));

    $left = phase43Findings($fixture, $run->id, RunSide::Left);
    $right = phase43Findings($fixture, $run->id, RunSide::Right);
    expect(array_column($left, 'outcome'))->toBe([Outcome::Ambiguous, Outcome::Ambiguous, Outcome::Ambiguous, Outcome::Ambiguous])
        ->and($left[0]->proof->reasons())->toBe([CompetitorBlocker::Ineligible])
        ->and($left[1]->proof->reasons())->toBe([CompetitorBlocker::Ineligible])
        ->and($left[2]->proof->reasons())->toBe([CompetitorBlocker::AmbiguousReference])
        ->and($left[3]->proof->reasons())->toBe([CompetitorBlocker::Ineligible])
        ->and($right[1]->outcome)->toBe(Outcome::Ineligible)
        ->and($right[3]->outcome)->toBe(Outcome::Ineligible)
        ->and($right[5]->proof->state)->toBe(SearchState::AmbiguousReference)
        ->and($right[5]->outcome)->toBe(Outcome::Ambiguous)
        ->and($right[7]->outcome)->toBe(Outcome::Ineligible);
});

it('checks forward and inverse boundary evidence without widening either admission filter and replays after changes', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->asMember(fn () => app(ManageConfigurations::class)->publishAndActivate(
        $fixture->actor, $fixture->configurationId, new MatchingPolicy(4, 2),
    ));
    $fixture->publish($fixture->left->prepare(<<<'CSV'
        2026-12-06,5,USD,Old,Inverse,,,,,,C
        2026-12-07,5,USD,L1,Competition,,,,,,C
        2026-12-07,5,USD,L2,OutsideOnly,,,,,,C
        2026-12-07,5,USD,L3,Unique,,,,,,C

        CSV));
    $fixture->publish($fixture->right->prepare(<<<'CSV'
        2026-12-07,-5,USD,R1,Competition,,,,,,D
        2026-12-07,-5,USD,R3,Unique,,,,,,D
        2026-12-08,-5,USD,R4,Competition,,,,,,D
        2026-12-09,-5,USD,R5,OutsideOnly,,,,,,D
        2026-12-10,-5,USD,R6,Unique,,,,,,D
        2026-12-08,-5,USD,R7,Inverse,,,,,,D

        CSV));
    $request = new RunRequest($fixture->configurationId, '2026-12-07', '2026-12-07', '2026-12-07', '2026-12-08', null, (string) Str::uuid());
    $run = phase43Load($fixture, $request);
    $replay = phase43Load($fixture, new RunRequest($fixture->configurationId, '2026-12-07', '2026-12-07', '2026-12-07', '2026-12-08', null, (string) Str::uuid()));
    $fixture->publish($fixture->right->prepare("2026-12-07,-5,USD,R3,Changed,,,,,,D\n2026-12-07,-5,USD,New,Unique,,,,,,D\n"));
    $fixture->asMember(fn () => app(ManageConfigurations::class)->publishAndActivate(
        $fixture->actor, $fixture->configurationId, new MatchingPolicy(8),
    ));
    phase43Evaluate($fixture, $run);
    phase43Evaluate($fixture, $replay);
    $left = phase43Findings($fixture, $run->id, RunSide::Left);
    $right = phase43Findings($fixture, $run->id, RunSide::Right);
    expect(array_column($left, 'outcome'))->toBe([Outcome::Ambiguous, Outcome::Unmatched, Outcome::Proposal])
        ->and($left[1]->proof->reasons())->toBe([CompetitorBlocker::OutsideReportingScope])
        ->and($right[3]->proof->reasons())->toBe([CompetitorBlocker::OutsideReportingScope])
        ->and($right[3]->outcome)->toBe(Outcome::Unmatched)
        ->and(count($left))->toBe(3)->and(count($right))->toBe(4)
        ->and($left)->toEqual(phase43Findings($fixture, $replay->id, RunSide::Left))
        ->and($right)->toEqual(phase43Findings($fixture, $replay->id, RunSide::Right));
});

it('keeps historically allocated evidence in the graph and classifies its own endpoint independently', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare("2026-09-17,5,USD,L,Ref,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R1,Ref,,,,,,C\n2026-09-17,5,USD,R2,Ref,,,,,,C\n"));
    $claimedId = DB::table('financial_transactions')->where('stable_external_id', 'R2')->value('id');
    DB::statement('ALTER TABLE reconciliation_purposes DISABLE TRIGGER reconciliation_purpose_revision');
    DB::table('reconciliation_purposes')->update(['allocation_revision' => 1]);
    app()->instance(HistoricalAvailability::class, new class($fixture->organizationId, $claimedId) implements HistoricalAvailability
    {
        public function __construct(private int $organization, private int $id) {}

        public function claimed(int $organizationId, ReconciliationPurpose $purpose, int $revision, array $transactionIds): array
        {
            return $organizationId === $this->organization && $purpose === ReconciliationPurpose::OrderCollection && $revision === 1
                ? array_values(array_intersect($transactionIds, [$this->id])) : [];
        }
    });
    $run = phase43Evaluate($fixture, phase43Load($fixture));
    $left = phase43Findings($fixture, $run->id, RunSide::Left);
    $right = phase43Findings($fixture, $run->id, RunSide::Right);
    expect($left[0]->outcome)->toBe(Outcome::Ambiguous)->and($left[0]->proof->degree)->toBe(2)
        ->and($left[0]->proof->reasons())->toBe([CompetitorBlocker::Allocated])
        ->and($right[1]->outcome)->toBe(Outcome::AlreadyReconciled);
    DB::table('reconciliation_purposes')->where('organization_id', $fixture->organizationId)->update(['allocation_revision' => 0]);
    DB::statement('ALTER TABLE reconciliation_purposes ENABLE TRIGGER reconciliation_purpose_revision');
});

it('makes checkpoints atomic and keeps staged outcomes behind both barriers and current authority', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $early = $fixture->admit();
    expect(fn () => $fixture->asMember(fn () => app(AdvanceMatching::class)->execute($fixture->actor, $early->id)))->toThrow(LogicException::class);
    $fixture->publish($fixture->left->prepare("2026-09-17,10,USD,L,Key,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,10,USD,R,Key,,,,,,C\n"));
    $run = phase43Load($fixture);
    $fixture->asMember(function () use ($fixture, $run): void {
        $advance = fn () => app(AdvanceMatching::class)->execute($fixture->actor, $run->id);
        expect($advance()->matchingStage)->toBe(MatchingStage::Searching);
        DB::statement('ALTER TABLE reconciliation_runs ADD CONSTRAINT phase43_fail_checkpoint CHECK (searched_left = 0)');
        expect($advance)->toThrow(QueryException::class)
            ->and(DB::table('reconciliation_run_findings')->count())->toBe(0);
        DB::statement('ALTER TABLE reconciliation_runs DROP CONSTRAINT phase43_fail_checkpoint');
        expect($advance()->searchedLeft)->toBe(1);
        expect(fn () => DB::table('reconciliation_run_findings')->where('run_id', $run->id)->update(['outcome' => 'proposal']))
            ->toThrow(QueryException::class);
        $right = DB::table('reconciliation_run_findings')->where('run_id', $run->id)->where('side', 'right');
        expect($advance()->matchingStage)->toBe(MatchingStage::Evaluating)
            ->and(fn () => $right->update(['outcome' => 'unmatched']))->toThrow(QueryException::class, 'Invalid reconciliation finding evaluation')
            ->and($advance()->evaluatedLeft)->toBe(1)
            ->and(phase43Findings($fixture, $run->id, RunSide::Left)[0]->outcome)->toBeNull()
            ->and(fn () => $right->update(['outcome' => 'unmatched']))->toThrow(QueryException::class, 'Reconciliation financial findings require both evaluated sides')
            ->and($advance()->matchingStage)->toBe(MatchingStage::Evaluated)
            ->and($advance()->matchingStage)->toBe(MatchingStage::Evaluated)
            ->and(DB::table('reconciliation_run_findings')->count())->toBe(2);
    });

    $viewer = User::factory()->create();
    addTestMember($fixture->left->fixture->source->organization, $viewer, OrganizationRole::Viewer);
    app(TenantContext::class)->runForMember($viewer, $fixture->organizationId, function () use ($viewer, $run): void {
        expect(app(Runs::class)->findings($viewer, $run->id, RunSide::Left)[0]->outcome)->toBe(Outcome::Proposal)
            ->and(fn () => app(AdvanceMatching::class)->execute($viewer, $run->id))->toThrow(AuthorizationException::class);
    });
    $fixture->asMember(function () use ($fixture, $run): void {
        DB::table('users')->where('id', $fixture->actor->id)->update(['email_verified_at' => null]);
        expect(fn () => app(AdvanceMatching::class)->execute($fixture->actor, $run->id))->toThrow(AuthorizationException::class);
    });
    $analyst = User::factory()->create();
    $membership = addTestMember($fixture->left->fixture->source->organization, $analyst, OrganizationRole::Analyst);
    app(TenantContext::class)->runForMember($analyst, $fixture->organizationId, function () use ($fixture, $analyst, $membership): void {
        $run = app(AdmitRun::class)->execute($analyst, $fixture->request());
        $membership->delete();
        expect(fn () => app(AdvanceMatching::class)->execute($analyst, $run->id))->toThrow(AuthorizationException::class);
    });
});

it('seals empty inputs and preserves the primary classification of excluded records', function (): void {
    $fixture = RunFixture::create();
    $fixture->publish($fixture->right->prepare("2026-09-17,0,USD,R,Key,,,,,,C\n", false), false);
    $run = phase43Evaluate($fixture, phase43Load($fixture));
    expect($run->matchingStage)->toBe(MatchingStage::Evaluated)
        ->and($run->evaluatedLeft)->toBe(0)->and($run->evaluatedRight)->toBe(1)
        ->and(phase43Findings($fixture, $run->id, RunSide::Right)[0]->outcome)->toBe(Outcome::Ineligible);
});
it('treats a bounded long accepted history as incomplete even with one observed canonical', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare("2026-09-17,5,USD,L,History,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R,History,,,,,,C\n"));
    $rightId = $fixture->right->fixture->source->id;
    $canonical = DB::table('financial_transactions')->where('data_source_id', $rightId)->value('id');
    $csv = '';
    for ($i = 1; $i <= 256; $i++) {
        $csv .= "2026-09-17,5,USD,synthetic-{$i},History,,,,,,C\n";
    }
    $batch = $fixture->right->prepare($csv);
    // Construct an isolated same-canonical accepted history using real prepared rows and all persistence constraints.
    $execution = $fixture->right->fixture->execution($batch, 2);
    DB::insert(<<<'SQL'
        INSERT INTO transaction_observations
            (organization_id,data_source_id,normalization_execution_id,import_batch_id,parsing_revision,
             import_row_id,financial_transaction_id,outcome,reference,recorded_at)
        SELECT organization_id,?, ?, import_batch_id,processing_revision,id,?,'observed','History',clock_timestamp()
        FROM import_rows WHERE organization_id = ? AND import_batch_id = ? AND processing_revision = ?
        SQL, [$rightId, $execution, $canonical, $fixture->organizationId, $batch->id, $batch->published_revision]);
    PersistenceFixture::publish($execution, 257, observed: 256);

    $run = phase43Evaluate($fixture, phase43Load($fixture));
    $left = phase43Findings($fixture, $run->id, RunSide::Left)[0];
    $right = phase43Findings($fixture, $run->id, RunSide::Right)[0];
    expect($left->proof->state)->toBe(SearchState::EvidenceLimited)
        ->and($left->proof->samples)->toBe([$canonical])
        ->and($left->proof->degree)->toBeNull()->and($left->outcome)->toBe(Outcome::SearchIncomplete)
        ->and($right->proof->degree)->toBe(1)->and($right->reciprocalIncomplete)->toBeTrue();
});

it('treats the same currency code with different pinned scales as structurally incompatible', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->publish($fixture->left->prepare("2026-09-17,10,USD,A,Key,,,,,,C\n"));
    app()->instance(CurrencyCatalog::class,
        new CurrencyCatalog([2 => ['USD' => [
            ['from' => '2026-09-17', 'until' => null, 'scale' => 3],
        ]]], 2));
    $fixture->publish($fixture->right->prepare("2026-09-17,1,USD,B,Key,,,,,,C\n"));
    $run = phase43Evaluate($fixture, phase43Load($fixture));
    expect(phase43Findings($fixture, $run->id, RunSide::Left)[0]->proof->degree)->toBe(0)
        ->and(phase43Findings($fixture, $run->id, RunSide::Right)[0]->outcome)->toBe(Outcome::Unmatched);
    $fixture->asMember(function () use ($fixture, $run): void {
        $reader = app(Runs::class);
        $left = $reader->inputs($fixture->actor, $run->id, RunSide::Left)[0]->money;
        $right = $reader->inputs($fixture->actor, $run->id, RunSide::Right)[0]->money;
        expect($left)->toBe(['minor_units' => '1000', 'currency' => 'USD', 'scale' => 2])
            ->and($right)->toBe(['minor_units' => '1000', 'currency' => 'USD', 'scale' => 3]);
    });
});

it('agrees with an exhaustive PostgreSQL fixture oracle under reversed source record order', function (bool $reverse): void {
    $fixture = RunFixture::create(stableRight: true);
    $fixture->asMember(fn () => app(ManageConfigurations::class)->publishAndActivate(
        $fixture->actor, $fixture->configurationId, new MatchingPolicy(8, 2),
    ));
    $vectors = [
        'left' => [
            'A1' => [17, 'a', 100], 'A2' => [18, 'b', 200], 'A3' => [18, 'a', 101],
            'A4' => [19, 'c', 310], 'A5' => [17, 'd', 400], 'A6' => [19, 'e', 501],
        ],
        'right' => [
            'B1' => [18, 'a', 100], 'B2' => [19, 'b', 200], 'B3' => [20, 'a', 101],
            'B4' => [21, 'c', 310], 'B5' => [20, 'd', 400], 'B6' => [19, 'e', 500],
        ],
    ];
    foreach ($vectors as $side => $records) {
        $csv = '';
        foreach ($reverse ? array_reverse($records, true) : $records as $key => [$day, $reference, $minor]) {
            $csv .= sprintf("2026-09-%02d,%d.%02d,USD,%s,%s,,,,,,C\n", $day, intdiv($minor, 100), $minor % 100, $key, $reference);
        }
        $fixture->publish(($side === 'left' ? $fixture->left : $fixture->right)->prepare($csv));
    }

    $request = new RunRequest($fixture->configurationId, '2026-09-17', '2026-09-19', '2026-09-17', '2026-09-20', 'USD', (string) Str::uuid());
    $run = phase43Evaluate($fixture, phase43Load($fixture, $request));
    $edges = [];
    foreach ($vectors['left'] as $a => [$leftDate, $leftReference]) {
        foreach ($vectors['right'] as $b => [$rightDate, $rightReference]) {
            if ($leftReference === $rightReference && $rightDate >= $leftDate && $rightDate <= $leftDate + 2) {
                $edges[$a][] = $b;
                $edges[$b][] = $a;
            }
        }
    }
    $labels = DB::table('financial_transactions')->pluck('stable_external_id', 'id')->all();
    foreach (RunSide::cases() as $side) {
        foreach (phase43Findings($fixture, $run->id, $side) as $result) {
            $label = $labels[$result->transactionId];
            $mates = $edges[$label] ?? [];
            expect($result->proof->degree)->toBe(count($mates));
            $opposite = $mates[0] ?? null;
            $expected = match (true) {
                $opposite === null => Outcome::Unmatched,
                count($mates) > 1 || count($edges[$opposite]) > 1 => Outcome::Ambiguous,
                $opposite === 'B4' => Outcome::Unmatched,
                in_array($label, ['A6', 'B6'], true) => Outcome::Discrepancy,
                default => Outcome::Proposal,
            };
            expect($result->outcome)->toBe($expected);
        }
    }
})->with([false, true]);
it('serializes competing processors on the exact next durable page', function (): void {
    $fixture = RunFixture::create(stableRight: true);
    $left = '';
    for ($i = 1; $i <= 65; $i++) {
        $left .= "2026-09-17,5,USD,L{$i},K{$i},,,,,,C\n";
    }
    $fixture->publish($fixture->left->prepare($left));
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,R,K1,,,,,,C\n"));
    $run = phase43Load($fixture);
    $advance = fn () => $fixture->asMember(fn () => app(AdvanceMatching::class)->execute($fixture->actor, $run->id));
    $advance();
    $worker = new Process([
        PHP_BINARY, base_path('tests/Fixtures/Reconciliation/run-process.php'),
        'phase43_matching_race', 'matching', (string) $fixture->actor->id, (string) $fixture->organizationId,
        (string) $run->id, (string) Str::uuid(),
    ], base_path(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'reconciliation_test',
        'DB_URL' => '', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'array'], timeout: 15);
    try {
        DB::transaction(function () use ($advance, $worker): void {
            expect($advance()->searchedLeft)->toBe(64);
            $worker->start();
            $deadline = hrtime(true) + 8_000_000_000;
            do {
                DB::statement('SELECT pg_stat_clear_snapshot()');
                if (DB::table('pg_stat_activity')->where('application_name', 'phase43_matching_race')
                    ->where('wait_event_type', 'Lock')->where('query', 'like', '%reconciliation_runs%')->exists()) {
                    return;
                }
                usleep(10_000);
            } while ($worker->isRunning() && hrtime(true) < $deadline);
            throw new RuntimeException('Candidate processor did not wait for the run lock.');
        });
        expect($worker->wait())->toBe(0, $worker->getErrorOutput().$worker->getOutput());
        expect(json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR)['searched_left'])->toBe(65)
            ->and(DB::table('reconciliation_run_findings')->count())->toBe(65)
            ->and(phase43Evaluate($fixture, $run)->matchingStage)->toBe(MatchingStage::Evaluated);
    } finally {
        $worker->stop();
    }
});

function phase43StructuralFinding(RunFixture $fixture, RunDetails $run, int $anchor, int $position, ?int $sample): array
{
    return [
        'organization_id' => $run->organizationId,
        'run_id' => $run->id,
        'transaction_id' => $anchor,
        'side' => 'left',
        'position' => $position,
        'opposite_source_id' => $fixture->right->fixture->source->id,
        'search_state' => 'complete',
        'degree' => $sample === null ? 0 : 1,
        'sample_ids' => $sample === null ? '{}' : '{'.$sample.'}',
        'blockers' => 0,
    ];
}

it('validates every attempted structural finding and preserves the exact durable checkpoint', function (): void {
    $fixture = ApplyFixture::pair(2);
    $other = ApplyFixture::pair();
    $run = phase43Load($fixture);
    $foreignRun = phase43Load($other);
    $fixture->publish($fixture->right->prepare("2026-09-17,5,USD,Later,K1,,,,,,C\n"));
    $fixture->asMember(fn () => app(AdvanceMatching::class)->execute($fixture->actor, $run->id));

    $canonicals = DB::table('financial_transactions')->where('organization_id', $fixture->organizationId)
        ->pluck('id', 'stable_external_id');
    $foreignSample = DB::table('financial_transactions')->where('organization_id', $other->organizationId)
        ->where('stable_external_id', 'R1')->value('id');
    $first = phase43StructuralFinding($fixture, $run, $canonicals['L1'], 1, $canonicals['R1']);
    $second = phase43StructuralFinding($fixture, $run, $canonicals['L2'], 2, $canonicals['R2']);
    $future = '{'.$canonicals['Later'].'}';
    $insert = static fn (array $rows): bool => DB::table('reconciliation_run_findings')->insert($rows);
    $invalidStructural = 'Invalid structural finding';
    $wrongSide = 'Reconciliation finding does not match the captured side';

    foreach ([
        ['P0002', null, fn () => $insert([$first, [...$second, 'organization_id' => $other->organizationId]])],
        ['P0002', null, fn () => $insert([[...$first, 'run_id' => $foreignRun->id, 'organization_id' => $other->organizationId]])],
        ['23514', $wrongSide, fn () => $insert([[...$first, 'side' => 'right']])],
        ['23514', $wrongSide, fn () => $insert([[...$first, 'opposite_source_id' => $fixture->left->fixture->source->id]])],
        ['23514', $invalidStructural, fn () => $insert([[...$first, 'sample_ids' => '{'.$foreignSample.'}']])],
        ['23514', $invalidStructural, fn () => $insert([$first, [...$second, 'sample_ids' => $future]])],
        ['23514', $invalidStructural, fn () => $insert([[...$first, 'position' => 65]])],
        ['23514', $invalidStructural, fn () => $insert([[...$first, 'degree' => 2, 'sample_ids' => '{'.$canonicals['R1'].','.$canonicals['R1'].'}']])],
        ['23514', 'check constraint', fn () => $insert([[...$first, 'degree' => 0]])],
        ['23514', 'check constraint', fn () => $insert([[...$first, 'search_state' => 'overflow']])],
        ['23505', null, fn () => $insert([$first, $first])],
        ['23514', $invalidStructural, function () use ($insert, $first, $future): void {
            $insert([$first]);
            DB::table('reconciliation_run_findings')->insertOrIgnore([...$first, 'sample_ids' => $future]);
        }],
        ['23514', 'not the next exact input prefix', function () use ($insert, $run, $second): void {
            $insert([$second]);
            DB::table('reconciliation_runs')->where('id', $run->id)->update(['searched_left' => 2]);
        }],
        ['23514', 'requires a durable checkpoint', function () use ($insert, $first, $second): void {
            $insert([$first, $second]);
            DB::statement('SET CONSTRAINTS reconciliation_finding_checkpoint IMMEDIATE');
        }],
    ] as [$state, $message, $operation]) {
        try {
            DB::transaction($operation);
            $this->fail("Expected PostgreSQL to reject the attempted write with SQLSTATE {$state}.");
        } catch (QueryException $failure) {
            expect($failure->errorInfo[0])->toBe($state);
            if ($message !== null) {
                expect($failure->errorInfo[2])->toContain($message);
            }
        }
        expect(DB::table('reconciliation_run_findings')->count())->toBe(0)
            ->and(DB::table('reconciliation_runs')->where('id', $run->id)->value('searched_left'))->toBe(0)
            ->and(DB::table('reconciliation_matches')->count())->toBe(0);
    }
    expect(phase43Evaluate($fixture, $run)->matchingStage)->toBe(MatchingStage::Evaluated);
});

it('commits exact structural finding pages across tenants and overlapping runs in the same statement', function (): void {
    $fixture = ApplyFixture::pair(2);
    $other = ApplyFixture::pair();
    $first = phase43Load($fixture);
    $overlap = phase43Load($fixture);
    $foreign = phase43Load($other);
    foreach ([[$fixture, $first], [$fixture, $overlap], [$other, $foreign]] as [$owner, $run]) {
        $owner->asMember(fn () => app(AdvanceMatching::class)->execute($owner->actor, $run->id));
    }

    $local = DB::table('financial_transactions')->where('organization_id', $fixture->organizationId)
        ->pluck('id', 'stable_external_id');
    $remote = DB::table('financial_transactions')->where('organization_id', $other->organizationId)
        ->pluck('id', 'stable_external_id');
    DB::transaction(function () use ($fixture, $other, $first, $overlap, $foreign, $local, $remote): void {
        DB::table('reconciliation_run_findings')->insert([
            phase43StructuralFinding($fixture, $first, $local['L1'], 1, $local['R1']),
            [...phase43StructuralFinding($other, $foreign, $remote['L1'], 1, $remote['R1']),
                'sample_ids' => '[2:2]={'.$remote['R1'].'}'],
            phase43StructuralFinding($fixture, $overlap, $local['L2'], 2, $local['R2']),
            phase43StructuralFinding($fixture, $first, $local['L2'], 2, $local['R2']),
            phase43StructuralFinding($fixture, $overlap, $local['L1'], 1, null),
        ]);
        DB::table('reconciliation_runs')->whereIn('id', [$first->id, $overlap->id])->update(['searched_left' => 2]);
        DB::table('reconciliation_runs')->where('id', $foreign->id)->update(['searched_left' => 1]);
    });

    expect(DB::table('reconciliation_runs')->orderBy('id')->pluck('searched_left', 'id')->all())
        ->toBe([$first->id => 2, $overlap->id => 2, $foreign->id => 1]);
    expect(DB::table('reconciliation_run_findings')->orderBy('run_id')->orderBy('position')
        ->get(['run_id', 'transaction_id', 'sample_ids', 'sole_transaction_id'])
        ->map(static fn (object $row): array => array_values((array) $row))->all())->toBe([
            [$first->id, $local['L1'], '{'.$local['R1'].'}', $local['R1']],
            [$first->id, $local['L2'], '{'.$local['R2'].'}', $local['R2']],
            [$overlap->id, $local['L1'], '{}', null],
            [$overlap->id, $local['L2'], '{'.$local['R2'].'}', $local['R2']],
            [$foreign->id, $remote['L1'], '[2:2]={'.$remote['R1'].'}', null],
        ]);
});
