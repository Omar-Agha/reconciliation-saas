<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Actions\AdvanceMatching;
use App\Modules\Reconciliation\Actions\LoadRunInputs;
use App\Modules\Reconciliation\Runs\RunStage;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;
use Tests\Fixtures\Reconciliation\RunExecutionFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$fixture = ApplyFixture::pair();
$run = $fixture->admit();
$fixture->asMember(function () use ($run, $fixture): void {
    $current = $run;
    while ($current->stage === RunStage::LoadingInputs) {
        $current = app(LoadRunInputs::class)->execute($fixture->actor, $run->id);
    }
    app(AdvanceMatching::class)->execute($fixture->actor, $run->id);
});

$delivery = RunExecutionFixture::reserve($run);
$before = RunExecutionFixture::execution($run);
config(['database.connections.audit471_lock' => config('database.connections.pgsql')]);
$blocker = DB::connection('audit471_lock');
$blocker->beginTransaction();
try {
    $blocker->statement('LOCK TABLE transaction_observations IN ACCESS EXCLUSIVE MODE');
    RunExecutionFixture::deliver($delivery);
} finally {
    $blocker->rollBack();
    DB::purge('audit471_lock');
}
$after = RunExecutionFixture::execution($run);
$findings = DB::table('reconciliation_run_findings')->where('run_id', $run->id)->count();
$matches = DB::table('reconciliation_matches')->where('run_id', $run->id)->count();
$expected = ['state' => 'pending', 'failure' => 'lock_contention', 'progress' => $before->progress, 'findings' => 0, 'matches' => 0];
$actual = ['state' => $after->state->value, 'failure' => $after->failure?->value, 'progress' => $after->progress,
    'findings' => $findings, 'matches' => $matches];
echo json_encode(['expected' => $expected, 'actual' => $actual], JSON_THROW_ON_ERROR).PHP_EOL;
exit($expected === $actual ? 0 : 1);
