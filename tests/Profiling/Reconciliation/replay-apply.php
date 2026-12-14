<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$fixture = ApplyFixture::pair(131);
$run = ApplyFixture::evaluated($fixture);
ApplyFixture::step($fixture, $run);

$classify = static function (string $sql): string {
    $sql = strtolower(ltrim($sql));

    return match (true) {
        str_contains($sql, 'f.sole_transaction_id as counterpart') => 'proposal',
        str_contains($sql, 'required_seen') => 'current evidence',
        str_contains($sql, 'select "match_id", "transaction_id"') => 'active claims',
        str_starts_with($sql, 'insert into reconciliation_matches') => 'match insert',
        str_starts_with($sql, 'insert into reconciliation_match_participants') => 'claim insert',
        str_starts_with($sql, 'insert into "audit_events"') => 'audit insert',
        str_starts_with($sql, 'update "reconciliation_purposes"') => 'revision',
        str_starts_with($sql, 'update reconciliation_run_findings') => 'disposition',
        str_starts_with($sql, 'update "reconciliation_runs"') => 'checkpoint',
        default => 'other',
    };
};
$record = false;
$explain = false;
$nested = false;
$statements = $plans = [];
DB::connection()->beforeExecuting(static function (string $sql, array $bindings, Connection $connection) use (
    &$explain, &$nested, &$plans, $classify,
): void {
    if (! $explain || $nested || ($operation = $classify($sql)) === 'other') {
        return;
    }
    $nested = true;
    $connection->beginTransaction();
    try {
        $plan = $connection->selectOne('EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS, FORMAT JSON) '.$sql, $bindings);
        $plans[$operation] = json_decode($plan->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR)[0];
    } finally {
        $connection->rollBack();
        $nested = false;
    }
});
DB::listen(static function (QueryExecuted $query) use (&$record, &$nested, &$statements, $classify): void {
    if ($record && ! $nested) {
        $statements[] = [$classify($query->sql), $query->time];
    }
});

foreach ([0 => 'early', 96 => 'deep'] as $position => $page) {
    while (DB::table('reconciliation_runs')->where('id', $run->id)->value('applied_left') < $position) {
        ApplyFixture::step($fixture, $run);
    }
    for ($sample = -1; $sample <= 8; $sample++) {
        $statements = $plans = [];
        $explain = $sample === 8;
        DB::beginTransaction();
        try {
            $record = true;
            $start = hrtime(true);
            $applied = ApplyFixture::step($fixture, $run);
            $action = hrtime(true);
            $record = $explain = false;
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            $constraints = hrtime(true);
            if ($applied->run->appliedLeft !== $position + 32 || count($applied->decisions) !== 32) {
                throw new RuntimeException('Apply replay did not process its expected 32 decisions.');
            }
            if ($sample >= 0) {
                echo json_encode([
                    'page' => $page, 'sample' => $sample, 'action_ms' => ($action - $start) / 1e6,
                    'deferred_ms' => ($constraints - $action) / 1e6, 'statements' => $statements, 'plans' => $plans,
                ], JSON_THROW_ON_ERROR).PHP_EOL;
            }
        } finally {
            $record = $explain = false;
            DB::rollBack();
        }
    }
    if (DB::table('reconciliation_matches')->where('run_id', $run->id)->count() !== $position) {
        throw new RuntimeException('Apply replay committed a match outside the durable test prefix.');
    }
}
