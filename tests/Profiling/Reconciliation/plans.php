<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/target.php';

$source = (string) getenv('AUDIT471_OUTPUT').'/worker.jsonl';
foreach (new SplFileObject($source) as $line) {
    if (trim($line) === '') {
        continue;
    }
    $sample = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($sample['event'] !== 'sample' || (isset($argv[1]) && (int) $argv[1] !== $sample['run'])) {
        continue;
    }
    DB::beginTransaction();
    try {
        DB::statement('SET TRANSACTION READ ONLY');
        DB::statement("SET LOCAL statement_timeout = '3s'");
        $result = DB::selectOne('EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS, FORMAT JSON) '.$sample['sql'], $sample['bindings']);
        $sample['plan'] = json_decode($result->{'QUERY PLAN'}, true, flags: JSON_THROW_ON_ERROR)[0];
        unset($sample['sql'], $sample['bindings']);
        echo json_encode($sample, JSON_THROW_ON_ERROR).PHP_EOL;
    } finally {
        DB::rollBack();
    }
}
