<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Queries\RunDetails;
use App\Modules\Reconciliation\Runs\RunStage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\RunFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$first = ApplyFixture::pair(2);
$foreign = ApplyFixture::pair();
$start = static function (RunFixture $fixture): RunDetails {
    return $fixture->asMember(function () use ($fixture): RunDetails {
        $run = $fixture->admit();
        while ($run->stage === RunStage::LoadingInputs) {
            $run = app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
        }

        return app(AdvanceMatching::class)->execute($fixture->actor, $run->id);
    });
};
$left = $start($first);
$overlap = $start($first);
$other = $start($foreign);

// The other tenant has different canonical IDs even though its synthetic external labels match.
$leftCanonicals = DB::table('financial_transactions')->where('organization_id', $first->organizationId)
    ->pluck('id', 'stable_external_id')->all();
$otherCanonicals = DB::table('financial_transactions')->where('organization_id', $foreign->organizationId)
    ->pluck('id', 'stable_external_id')->all();
$first->publish($first->right->prepare("2026-09-17,5,USD,Later,K1,,,,,,C\n"));
$later = DB::table('financial_transactions')->where('organization_id', $first->organizationId)->where('stable_external_id', 'Later')->value('id');

$finder = static fn (RunFixture $fixture, RunDetails $run, int $anchor, int $candidate, int $position): array => [
    'organization_id' => $fixture->organizationId,
    'run_id' => $run->id,
    'transaction_id' => $anchor,
    'side' => 'left',
    'position' => $position,
    'opposite_source_id' => $fixture->right->fixture->source->id,
    'search_state' => 'complete',
    'degree' => 1,
    'sample_ids' => '{'.$candidate.'}',
    'blockers' => 0,
];
$one = $finder($first, $left, $leftCanonicals['L1'], $leftCanonicals['R1'], 1);
$two = $finder($first, $left, $leftCanonicals['L2'], $leftCanonicals['R2'], 2);
$similar = [...$one, 'run_id' => $overlap->id];
$similarSecond = [...$two, 'run_id' => $overlap->id];
$otherRow = $finder($foreign, $other, $otherCanonicals['L1'], $otherCanonicals['R1'], 1);
$insert = static fn (array $rows): bool => DB::table('reconciliation_run_findings')->insert($rows);
$checkpoint = static function (RunDetails $run, int $size): void {
    DB::table('reconciliation_runs')->where('organization_id', $run->organizationId)->where('id', $run->id)
        ->update(['searched_left' => $size]);
};

$cases = [
    'single valid write and partial page' => [null, function () use ($insert, $checkpoint, $other, $otherRow): void {
        $insert([$otherRow]);
        $checkpoint($other, 1);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }],
    'valid mixed tenant and overlapping same-purpose runs' => [null, function () use ($insert, $checkpoint, $left, $overlap, $other, $one, $two, $similar, $similarSecond, $otherRow): void {
        $insert([$one, $otherRow, $similarSecond, $two, $similar]);
        $checkpoint($left, 2);
        $checkpoint($overlap, 2);
        $checkpoint($other, 1);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }],
    'foreign tenant with valid local row' => ['P0002', fn () => $insert([$one, [...$two, 'organization_id' => $foreign->organizationId]])],
    'wrong run captured input pointer' => ['P0002', fn () => $insert([[...$one, 'transaction_id' => $otherCanonicals['L1']]])],
    'reversed side' => ['23514', fn () => $insert([[...$one, 'side' => 'right']])],
    'wrong opposite source' => ['23514', fn () => $insert([[...$one, 'opposite_source_id' => $first->left->fixture->source->id]])],
    'foreign sample' => ['23514', fn () => $insert([[...$one, 'sample_ids' => '{'.$otherCanonicals['R1'].'}']])],
    'publication beyond cutoff' => ['23514', fn () => $insert([$one, [...$two, 'sample_ids' => '{'.$later.'}']])],
    'duplicate samples' => ['23514', fn () => $insert([[...$one, 'degree' => 2, 'sample_ids' => '{'.$leftCanonicals['R1'].','.$leftCanonicals['R1'].'}']])],
    'malformed completeness' => ['23514', fn () => $insert([[...$one, 'search_state' => 'overflow']])],
    'malformed degree' => ['23514', fn () => $insert([[...$one, 'degree' => 0]])],
    'duplicate finding' => ['23505', fn () => $insert([$one, $one])],
    'noncontiguous checkpoint prefix' => ['23514', function () use ($insert, $checkpoint, $left, $two): void {
        $insert([$two]);
        $checkpoint($left, 2);
    }],
    'deferred checkpoint missing' => ['23514', function () use ($insert, $one, $two): void {
        $insert([$one, $two]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }],
    'invalid conflict attempt still triggers BEFORE ROW' => ['23514', function () use ($insert, $one, $later): void {
        $insert([$one]);
        DB::table('reconciliation_run_findings')->insertOrIgnore([...$one, 'sample_ids' => '{'.$later.'}']);
    }],
    'one sample with a nonstandard array lower bound' => [null, function () use ($insert, $checkpoint, $other, $otherRow, $otherCanonicals): void {
        $insert([[...$otherRow, 'sample_ids' => '[2:2]={'.$otherCanonicals['R1'].'}']]);
        $checkpoint($other, 1);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }],
];
$runIds = [$left->id, $overlap->id, $other->id];
$results = [];
foreach (['A', 'B'] as $arm) {
    DB::beginTransaction();
    try {
        if ($arm === 'B') {
            DB::unprepared(file_get_contents(__DIR__.'/finding-prototype.sql'));
        }
        foreach ($cases as $name => [$expected, $operation]) {
            DB::beginTransaction();
            try {
                $actual = null;
                $operation();
                $rows = DB::table('reconciliation_run_findings')->whereIn('run_id', $runIds)->orderBy('organization_id')->orderBy('run_id')->orderBy('position')->get()->map(
                    static fn (object $row): array => (array) $row,
                )->all();
            } catch (QueryException $exception) {
                $actual = $exception->errorInfo[0];
                $rows = [];
            } finally {
                DB::rollBack();
            }
            if ($actual !== $expected || DB::table('reconciliation_run_findings')->whereIn('run_id', $runIds)->exists()
                || DB::table('reconciliation_matches')->whereIn('run_id', $runIds)->exists()
                || DB::table('reconciliation_runs')->whereIn('id', $runIds)->where('searched_left', '<>', 0)->exists()) {
                throw new RuntimeException("$arm $name expected ".($expected ?? 'success').', observed '.($actual ?? 'success'));
            }
            $results[$arm][$name] = ['state' => $actual, 'rows' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
        }
    } finally {
        DB::rollBack();
    }
}
if ($results['A'] !== $results['B']) {
    throw new RuntimeException('Finding integrity outcomes differ.');
}
echo json_encode($results, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
