<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';
require __DIR__.'/reciprocal-lookup.php';

$source = new SplFileObject($argv[1] ?? (string) getenv('AUDIT471_OUTPUT').'/worker.jsonl');
$variant = $argv[2] ?? 'join';
$compared = 0;
foreach ($source as $line) {
    if (trim($line) === '') {
        continue;
    }
    $sample = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if (isset($sample['proposal_query'])) {
        $sample = $sample['proposal_query'] + ['ordinal' => $sample['page']];
    } elseif (($sample['event'] ?? null) !== 'sample' || $sample['label'] !== 'proposal_read') {
        continue;
    }

    $queries = ['baseline' => $sample['sql'], 'candidate' => exactReciprocalLookup($sample['sql'], $variant)];
    $bindings = $sample['bindings'];
    $result = ['ordinal' => $sample['ordinal'], 'bindings' => $bindings];
    DB::transaction(static function () use (&$result, $queries, $bindings): void {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        DB::statement("SET LOCAL statement_timeout = '4s'");
        for ($round = 0; $round < 13; $round++) {
            $rows = [];
            $order = $round % 2 === 0 ? $queries : array_reverse($queries, preserve_keys: true);
            foreach ($order as $arm => $query) {
                $start = hrtime(true);
                $rows[$arm] = DB::select($query, $bindings);
                if ($round > 0) {
                    $result['samples_ms'][$arm][] = (hrtime(true) - $start) / 1e6;
                }
            }
            if ($rows['baseline'] === [] || serialize($rows['baseline']) !== serialize($rows['candidate'])) {
                throw new RuntimeException('Proposal SQL did not return identical ordered endpoint rows.');
            }
        }
        $result['rows'] = count($rows['baseline']);
        $result['rows_sha256'] = hash('sha256', serialize($rows['baseline']));
        foreach ($queries as $arm => $query) {
            $plan = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, SETTINGS, FORMAT JSON) '.$query, $bindings);
            $result['plans'][$arm] = json_decode($plan->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR)[0];
        }
    });
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    $compared++;
}
if ($compared === 0) {
    throw new RuntimeException('No captured proposal queries found.');
}
