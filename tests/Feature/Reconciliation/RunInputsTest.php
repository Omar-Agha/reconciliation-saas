<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Models\ReconciliationRun;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Reconciliation\Queries\Runs;
use App\Modules\Reconciliation\Runs\CapturedInput;
use App\Modules\Reconciliation\Runs\HistoricalAvailability;
use App\Modules\Reconciliation\Runs\RunFailure;
use App\Modules\Reconciliation\Runs\RunSemantics;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Reconciliation\Runs\RunStage;
use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Queries\PublishedInputs;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\RunFixture;

it('loads the original membership, references and holds after later publication and preserves exact amounts', function (): void {
    $fixture = RunFixture::create();
    $fixture->publish($fixture->left->prepare("2026-09-17,90071992547409.93,USD,0001,base,,,,,,C\n2026-09-17,12.00,USD,0002,,,,,,,C\n2026-09-17,13.00,USD,0003,,,,,,,C\n"));
    $pinned = $fixture->admit();
    expect($pinned->left['cutoff'])->toBe(1)->and($pinned->right['cutoff'])->toBe(0);
    $fixture->publish($fixture->left->prepare("2026-09-17,90071992547409.93,USD,0001,alternate,,,,,,C\n2026-09-17,99.00,USD,0002,,,,,,,C\n2026-09-17,13.001,USD,0003,,,,,,,C\n2026-09-17,14.00,USD,0004,,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,0,JPY,Z,,,,,,,\n", false), false);
    $fresh = $fixture->admit();
    $fixture->asMember(function () use ($fixture, $pinned, $fresh): void {
        $loader = app(LoadRunInputs::class);
        $runs = app(Runs::class);
        foreach ([$pinned, $fresh] as $entry) {
            $loader->execute($fixture->actor, $entry->id);
            expect($loader->execute($fixture->actor, $entry->id)->stage)->toBe(RunStage::InputsLoaded);
        }

        $old = $runs->inputs($fixture->actor, $pinned->id, RunSide::Left);
        $new = $runs->inputs($fixture->actor, $fresh->id, RunSide::Left);
        $right = $runs->inputs($fixture->actor, $fresh->id, RunSide::Right);
        $boundary = ReconciliationRun::query()->findOrFail($pinned->id)->publishedBoundary();
        expect($old)->toHaveCount(3)->and($new)->toHaveCount(4)
            ->and($old[0]->money)->toBe(['minor_units' => '9007199254740993', 'currency' => 'USD', 'scale' => 2])
            ->and($old[0]->reference)->toBe('base')->and($old[0]->referenceObservationId)->toBe($old[0]->originObservationId)
            ->and($new[0]->referenceAmbiguous)->toBeTrue()->and($new[0]->reference)->toBeNull()
            ->and($new[1]->referenceAmbiguous)->toBeFalse()
            ->and($old[1]->ineligibility)->toBe([])->and($new[1]->ineligibility)->toBe([EligibilityReason::PublishedConflict])
            ->and($old[2]->ineligibility)->toBe([])->and($new[2]->ineligibility)->toBe([EligibilityReason::PublishedTrustedKeyRejection])
            ->and(app(PublishedInputs::class)->currentEligibility($fixture->actor, $boundary, $old[1]->sourceId, $old[1]->transactionId))
            ->toBe([EligibilityReason::PublishedConflict])
            ->and($runs->inputs($fixture->actor, $pinned->id, RunSide::Right))->toBe([])
            ->and($right[0]->ineligibility)->toBe([EligibilityReason::ZeroAmount, EligibilityReason::RowIdentity])
            ->and($right[0]->direction)->toBeNull()->and($right[0]->allocationAvailable)->toBeTrue();
    });
});

it('loads a sparse multi-page currency window and commits exact side checkpoints independently', function (): void {
    $fixture = RunFixture::create();
    $rows = '';
    for ($i = 1; $i <= 270; $i++) {
        $currency = $i % 2 === 0 ? 'JPY' : 'USD';
        $rows .= "2026-09-17,10,{$currency},{$i},ref{$i},,,,,,C\n";
    }
    $rows .= "2026-10-12,9,USD,out,refOut,,,,,,C\n";
    $fixture->publish($fixture->left->prepare($rows));
    $fixture->publish($fixture->right->prepare("2026-10-11,4,USD,one,,,,,,,C\n", false), false);
    $run = $fixture->admit($fixture->request(currency: 'USD'));

    $fixture->asMember(function () use ($fixture, $run): void {
        $loader = app(LoadRunInputs::class);
        $runs = app(Runs::class);
        $first = $loader->execute($fixture->actor, $run->id);
        expect($first->left['count'])->toBe(127)->and($first->left['done'])->toBeFalse()->and($first->right['count'])->toBe(0);
        $second = $loader->execute($fixture->actor, $run->id);
        expect($second->left['count'])->toBe(135)->and($second->left['done'])->toBeTrue()
            ->and($second->right['done'])->toBeFalse()->and($second->stage)->toBe(RunStage::LoadingInputs);
        $sealed = $loader->execute($fixture->actor, $run->id);
        expect($sealed->stage)->toBe(RunStage::InputsLoaded)->and($sealed->right['count'])->toBe(1)
            ->and($loader->execute($fixture->actor, $run->id))->toEqual($sealed);
        $firstPage = $runs->inputs($fixture->actor, $run->id, RunSide::Left, limit: 128);
        $last = $firstPage[127];
        $tail = $runs->inputs($fixture->actor, $run->id, RunSide::Left, ['date' => $last->civilDate, 'id' => $last->transactionId]);

        expect($firstPage[0]->reference)->toBe('ref1')->and($tail)->toHaveCount(7)
            ->and($tail[0]->reference)->toBe('ref257')
            ->and(array_unique(array_map(fn ($record) => $record->money['currency'], [...$firstPage, ...$tail])))->toBe(['USD']);
    });
});

it('rejects forged, skipped, duplicate and uncheckpointed rows and rolls back an interrupted checkpoint', function (): void {
    $fixture = RunFixture::create();
    $fixture->publish($fixture->left->prepare("2026-09-17,1,USD,A,refA,,,,,,C\n2026-09-17,2,USD,B,refB,,,,,,C\n"));
    $fixture->publish($fixture->right->prepare("2026-09-17,3,USD,C,,,,,,,C\n", false), false);
    $admitted = $fixture->admit();

    $fixture->asMember(function () use ($fixture, $admitted): void {
        $run = ReconciliationRun::query()->findOrFail($admitted->id);
        $input = app(PublishedInputs::class)->page($fixture->actor, $run->publishedBoundary(), $run->left_source_id, $run->left_from, $run->left_through);
        $first = CapturedInput::columns($run, RunSide::Left, $input[0], true);
        $second = CapturedInput::columns($run, RunSide::Left, $input[1], true);
        $advance = fn (array $change) => DB::table('reconciliation_runs')->where('id', $run->id)->update($change);
        $cursor = ['left_count' => 1, 'left_cursor_id' => $second['transaction_id'], 'left_cursor_date' => $second['civil_date']];

        foreach ([
            fn () => DB::table('reconciliation_run_records')->insert([...$first, 'side' => 'right']),
            fn () => DB::table('reconciliation_run_records')->insert([...$first, 'organization_id' => $run->organization_id + 100]),
            fn () => DB::table('reconciliation_run_records')->insert([...$first, 'source_id' => $run->right_source_id]),
            fn () => DB::table('reconciliation_run_records')->insert([...$first, 'creation_sequence' => 9]),
            fn () => DB::table('reconciliation_run_records')->insert([...$first, 'amount_minor' => '123']),
            fn () => DB::table('reconciliation_run_records')->insert([$first, $first]),
            fn () => DB::table('reconciliation_run_records')->insert($first),
            fn () => $advance($cursor),
            fn () => $advance(['left_done' => true]),
            fn () => DB::transaction(function () use ($second, $advance, $cursor): void {
                DB::table('reconciliation_run_records')->insert($second);
                $advance($cursor);
            }),
        ] as $invalid) {
            expect($invalid)->toThrow(QueryException::class);
        }

        $loader = app(LoadRunInputs::class);
        DB::statement('ALTER TABLE reconciliation_runs ADD CONSTRAINT phase42_checkpoint_failure CHECK (left_count = 0)');
        expect(fn () => $loader->execute($fixture->actor, $run->id))->toThrow(QueryException::class)
            ->and(DB::table('reconciliation_run_records')->count())->toBe(0)
            ->and($run->refresh()->left_count)->toBe(0);
        DB::statement('ALTER TABLE reconciliation_runs DROP CONSTRAINT phase42_checkpoint_failure');
        expect($loader->execute($fixture->actor, $run->id)->left['count'])->toBe(2)
            ->and(fn () => DB::table('reconciliation_run_records')->update(['reference_value' => 'tampered']))
            ->toThrow(QueryException::class);
    });
});

it('uses the pinned purpose revision for synthetic opening and closing intervals and fails closed without authoritative history', function (): void {
    $fixture = RunFixture::create();
    $fixture->publish($fixture->left->prepare("2026-09-17,2,USD,A,,,,,,,C\n2026-09-17,3,USD,B,,,,,,,C\n2026-09-17,4,USD,C,,,,,,,C\n"));
    [$first, $second, $third] = DB::table('financial_transactions')->orderBy('id')->pluck('id')->all();
    DB::statement('ALTER TABLE reconciliation_purposes DISABLE TRIGGER reconciliation_purpose_revision');
    DB::table('reconciliation_purposes')->update(['allocation_revision' => 2]);
    $run = $fixture->admit();
    $unavailable = $fixture->admit();
    expect($run->allocationRevision)->toBe(2);
    $fixture->asMember(fn () => expect(app(LoadRunInputs::class)->execute($fixture->actor, $unavailable->id)->failure)
        ->toBe(RunFailure::AvailabilityUnavailable));

    DB::statement('CREATE TEMP TABLE phase42_test_intervals (organization_id bigint, purpose text, canonical bigint, opened bigint, closed bigint)');
    foreach ([
        [$fixture->organizationId, 'order_collection', $first, 2, 4],
        [$fixture->organizationId, 'order_collection', $second, 1, 2],
        [$fixture->organizationId, 'provider_settlement', $third, 1, null],
        [$fixture->organizationId + 1, 'order_collection', $third, 1, null],
        [$fixture->organizationId, 'order_collection', $third, 3, null],
    ] as [$org, $purpose, $canonical, $opened, $closed]) {
        DB::table('phase42_test_intervals')->insert(compact('purpose', 'canonical', 'opened', 'closed') + ['organization_id' => $org]);
    }
    app()->instance(HistoricalAvailability::class, new class implements HistoricalAvailability
    {
        public function claimed(int $organizationId, ReconciliationPurpose $purpose, int $revision, array $transactionIds): array
        {
            return DB::table('phase42_test_intervals')->where('organization_id', $organizationId)->where('purpose', $purpose->value)
                ->whereIn('canonical', $transactionIds)->where('opened', '<=', $revision)
                ->where(fn ($query) => $query->whereNull('closed')->orWhere('closed', '>', $revision))->pluck('canonical')->all();
        }
    });
    DB::table('reconciliation_purposes')->update(['allocation_revision' => 4]);

    $fixture->asMember(function () use ($fixture, $run, $first, $third): void {
        $loader = app(LoadRunInputs::class);
        $latest = $fixture->admit();
        $loader->execute($fixture->actor, $run->id);
        $loader->execute($fixture->actor, $latest->id);
        $runs = app(Runs::class);
        expect(array_column($runs->inputs($fixture->actor, $run->id, RunSide::Left), 'allocationAvailable'))->toBe([false, true, true])
            ->and(array_column($runs->inputs($fixture->actor, $latest->id, RunSide::Left), 'allocationAvailable'))->toBe([true, true, false])
            ->and(app(HistoricalAvailability::class)->claimed($fixture->organizationId, ReconciliationPurpose::ProviderSettlement, 2, [$first, $third]))
            ->toBe([$third]);
    });
    DB::table('reconciliation_purposes')->where('organization_id', $fixture->organizationId)->update(['allocation_revision' => 0]);
    DB::statement('ALTER TABLE reconciliation_purposes ENABLE TRIGGER reconciliation_purpose_revision');
});

it('fails rather than truncating when one more canonical exceeds the pinned side limit', function (): void {
    $fixture = RunFixture::create();
    $fixture->publish($fixture->left->prepare("2026-09-17,1,USD,A,,,,,,,C\n2026-09-17,2,USD,B,,,,,,,C\n2026-09-17,3,USD,C,,,,,,,C\n"));
    $run = $fixture->admit();
    $first = DB::table('financial_transactions')->orderBy('id')->first();

    // Exercise the real 100,000/sentinel boundary without constructing 99,999 preceding records in every regression.
    DB::transaction(function () use ($run, $first): void {
        DB::statement('ALTER TABLE reconciliation_runs DISABLE TRIGGER reconciliation_run_lifecycle');
        DB::table('reconciliation_runs')->where('id', $run->id)->update([
            'left_count' => RunSemantics::MAX_INPUTS_PER_SIDE - 1,
            'left_cursor_id' => $first->id,
            'left_cursor_date' => $first->transaction_date,
        ]);
        DB::statement('SET CONSTRAINTS reconciliation_execution_commit IMMEDIATE');
        DB::statement('ALTER TABLE reconciliation_runs ENABLE TRIGGER reconciliation_run_lifecycle');
    });
    $overflow = $fixture->asMember(fn () => app(LoadRunInputs::class)->execute($fixture->actor, $run->id));
    expect($overflow->stage)->toBe(RunStage::Failed)->and($overflow->failure)->toBe(RunFailure::ScopeExceeded)
        ->and($overflow->left['count'])->toBe(99_999)->and($overflow->left['done'])->toBeFalse()
        ->and(DB::table('reconciliation_run_records')->count())->toBe(0);
});
