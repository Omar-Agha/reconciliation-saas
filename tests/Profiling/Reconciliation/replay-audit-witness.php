<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reconciliation\ApplyFixture;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, (string) $error.PHP_EOL);
    exit(1);
});
require __DIR__.'/target.php';
require __DIR__.'/audit-witness-prototype.php';

$variant = $argv[1] ?? '';
$initialStats = $argv[2] ?? '';
if (! in_array($initialStats, ['missing', 'stale'], true) || DB::scalar("SELECT current_setting('auto_explain.log_nested_statements', true)") !== 'on') {
    throw new InvalidArgumentException('Choose missing or stale statistics and load nested auto_explain.');
}
DB::unprepared(auditWitnessDefinition($variant));

$fixture = ApplyFixture::pair(192);
$run = ApplyFixture::evaluated($fixture);
ApplyFixture::step($fixture, $run);
if ($initialStats === 'stale') {
    DB::statement('ANALYZE audit_events');
}

$history = 0;
foreach ([0, 1000, 4000, 8000, 8000, 8000] as $sample => $total) {
    if ($sample === 4) {
        DB::statement('ANALYZE audit_events');
    }
    $state = $sample < 4 ? $initialStats : 'refreshed';
    DB::beginTransaction();
    try {
        $page = ApplyFixture::step($fixture, $run);
        if (count($page->decisions) !== 32 || $page->run->appliedLeft !== 32 * ($sample + 1)) {
            throw new RuntimeException('Expected an authoritative 32-decision Apply page.');
        }
        if ($total > $history) {
            DB::insert(<<<'SQL'
                INSERT INTO audit_events (actor_user_id, organization_id, action, target_type, target_id, metadata, created_at)
                SELECT ?, ?, 'profiling.audit_history', 'SyntheticHistory', n::text,
                       jsonb_build_object('sample', n, 'evidence', repeat(md5(n::text), 6)),
                       clock_timestamp() - interval '100 days'
                FROM generate_series(?::int, ?::int) n
                SQL, [$fixture->actor->id, $fixture->organizationId, $history + 1, $total]);
        }
        $stats = DB::selectOne(<<<'SQL'
            SELECT s.last_analyze, s.last_autoanalyze, c.reltuples, c.relpages,
                   (SELECT count(*) FROM pg_stats WHERE schemaname = 'public' AND tablename = 'audit_events') AS columns
            FROM pg_stat_user_tables s JOIN pg_class c ON c.oid = s.relid
            WHERE s.relid = 'audit_events'::regclass
            SQL);

        DB::selectOne("SELECT set_config('application_name', ?, true)", ["witness-$variant-$initialStats-$sample"]);
        DB::statement("SET LOCAL auto_explain.log_min_duration = '0ms'");
        $start = hrtime(true);
        DB::commit();
        $elapsed = (hrtime(true) - $start) / 1e6;
        echo json_encode([
            'variant' => $variant, 'state' => $state, 'sample' => $sample, 'history' => $total,
            'stats' => $stats, 'applied_left' => $page->run->appliedLeft, 'commit_ms' => $elapsed,
        ], JSON_THROW_ON_ERROR).PHP_EOL;
        $history = $total;
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
}

if (DB::table('reconciliation_matches')->where('run_id', $run->id)->count() !== 192) {
    throw new RuntimeException('Expected every measured Apply page to commit.');
}
