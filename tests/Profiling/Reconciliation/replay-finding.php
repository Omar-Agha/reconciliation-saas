<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Runs\RunStage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$fixture = ApplyFixture::pair(193);
$run = $fixture->admit();
$search = fn () => $fixture->asMember(fn () => app(AdvanceMatching::class)->execute($fixture->actor, $run->id));
$fixture->asMember(function () use ($run, $fixture): void {
    while ($run->stage === RunStage::LoadingInputs) {
        $run = app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
    }
});
$search();

$capture = false;
$insert = $checkpoint = null;
DB::listen(static function (QueryExecuted $event) use (&$capture, &$insert, &$checkpoint): void {
    if (! $capture) {
        return;
    }
    if (str_starts_with($event->sql, 'insert into "reconciliation_run_findings"')) {
        $insert = [$event->sql, $event->bindings];
    }
    if (str_starts_with($event->sql, 'update "reconciliation_runs" set "searched_left"')) {
        $checkpoint = [$event->sql, $event->bindings];
    }
});

$prototype = file_get_contents(__DIR__.'/finding-prototype.sql');
$samples = max(1, min(40, (int) ($argv[1] ?? 12)));
foreach ([0 => 'early', 2 => 'deep', 3 => 'partial'] as $ordinal => $page) {
    while (DB::table('reconciliation_runs')->where('id', $run->id)->value('searched_left') < $ordinal * 64) {
        $search();
    }
    $insert = $checkpoint = null;
    DB::beginTransaction();
    try {
        $capture = true;
        $search();
    } finally {
        $capture = false;
        DB::rollBack();
    }
    if ($insert === null || $checkpoint === null) {
        throw new RuntimeException("Missing replay SQL for $page.");
    }

    // Prime both paths. Alternate which arm goes first for each measured pair.
    for ($sample = -2; $sample < $samples; $sample++) {
        foreach ($sample % 2 === 0 ? ['A', 'B'] : ['B', 'A'] as $arm) {
            DB::beginTransaction();
            try {
                if ($arm === 'B') {
                    DB::unprepared($prototype);
                }
                DB::statement("SET LOCAL lock_timeout = '500ms'");
                DB::statement("SET LOCAL statement_timeout = '3s'");
                $start = hrtime(true);
                $explain = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS, FORMAT JSON) '.$insert[0], $insert[1]);
                $inserted = hrtime(true);
                DB::update($checkpoint[0], $checkpoint[1]);
                $updated = hrtime(true);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
                $checked = hrtime(true);
                if ($sample >= 0) {
                    echo json_encode([
                        'arm' => $arm, 'page' => $page, 'sample' => $sample,
                        'insert_client_ms' => ($inserted - $start) / 1e6,
                        'checkpoint_ms' => ($updated - $inserted) / 1e6,
                        'deferred_ms' => ($checked - $updated) / 1e6,
                        'plan' => json_decode($explain->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR)[0],
                    ], JSON_THROW_ON_ERROR).PHP_EOL;
                }
            } finally {
                DB::rollBack();
            }
        }
    }
    if (DB::table('reconciliation_runs')->where('id', $run->id)->value('searched_left') !== $ordinal * 64) {
        throw new RuntimeException('An experimental replay advanced the durable prefix.');
    }
}
