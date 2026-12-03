<?php

declare(strict_types=1);

use App\Modules\Ingestion\Validation\FinancialEvaluators;

it('replays exact version 1 financial values and diagnostics', function (array $bindings, array $settings, array $cells, bool $repeated, array $expected): void {
    $evaluator = (new FinancialEvaluators)->resolve(1, $bindings, $settings);

    expect($evaluator->interpret($cells, $repeated))->toBe($expected);
})->with(require __DIR__.'/../Fixtures/Ingestion/financial-replay-v1.php');
