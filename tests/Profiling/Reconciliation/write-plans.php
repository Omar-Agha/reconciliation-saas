<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Runs\MatchingStage;
use App\Modules\Reconciliation\Runs\RunStage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$fixture = ApplyFixture::pair(65);
$run = $fixture->admit();
$next = $fixture->asMember(function () use ($fixture, $run) {
    $current = $run;
    while ($current->stage === RunStage::LoadingInputs) {
        $current = app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
    }

    return app(AdvanceMatching::class)->execute($fixture->actor, $run->id);
});

$sample = null;
$record = false;
DB::listen(static function (QueryExecuted $event) use (&$sample, &$record): void {
    if ($record && preg_match('/\Ainsert into ("reconciliation_run_findings"|reconciliation_matches) /i', trim($event->sql))) {
        $sample = [$event->sql, $event->bindings];
    }
});

$explain = static function (string $label, Closure $page) use (&$sample, &$record): void {
    $sample = null;
    DB::beginTransaction();
    try {
        $record = true;
        $page();
    } finally {
        $record = false;
        DB::rollBack();
    }
    if ($sample === null) {
        throw new RuntimeException("Missing SQL for $label.");
    }

    DB::beginTransaction();
    try {
        DB::statement("SET LOCAL lock_timeout = '500ms'");
        DB::statement("SET LOCAL statement_timeout = '3s'");
        [$sql, $bindings] = $sample;
        $plan = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS, FORMAT JSON) '.$sql, $bindings);
        echo json_encode(['label' => $label, 'plan' => json_decode($plan->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR)[0]],
            JSON_THROW_ON_ERROR).PHP_EOL;
    } finally {
        DB::rollBack();
    }
};

if ($next->matchingStage !== MatchingStage::Searching) {
    throw new RuntimeException('Expected the empty search prefix.');
}
$explain('64 structural finding inserts', fn () => $fixture->asMember(
    fn () => app(AdvanceMatching::class)->execute($fixture->actor, $run->id),
));

$evaluated = ApplyFixture::evaluated($fixture, $next);
ApplyFixture::step($fixture, $evaluated);
$explain('32 authoritative match inserts', fn () => ApplyFixture::step($fixture, $evaluated));
if (DB::table('reconciliation_matches')->where('run_id', $run->id)->exists()) {
    throw new RuntimeException('The write-plan sample committed a match.');
}
