<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\Reconciliation\Runs\RunSide;

/**
 * @phpstan-type Bucket array{records:int,primary_minor:string,discrepancies:int,signed_delta_minor:string,absolute_delta_minor:string}
 * @phpstan-type Unit array{side:string,currency:string,scale:int,admitted:int,accepted:int,previously_reconciled:int,unresolved:int,primary_minor:string,
 *     accepted_minor:string,previously_reconciled_minor:string,unresolved_minor:string,discrepancies:int,signed_delta_minor:string,absolute_delta_minor:string}
 */
final readonly class ReconciliationReport
{
    /** @param array<string,Bucket> $outcomes @param list<Unit> $units */
    public function __construct(public RunDetails $run, public array $outcomes, public array $units) {}

    /** @return array{admitted:int,accepted:int,previously_reconciled:int,unresolved:int} */
    public function recordCounts(RunSide $side): array
    {
        $counts = ['admitted' => 0, 'accepted' => 0, 'previously_reconciled' => 0, 'unresolved' => 0];
        foreach ($this->units as $unit) {
            if ($unit['side'] === $side->value) {
                foreach (array_keys($counts) as $key) {
                    $counts[$key] += $unit[$key];
                }
            }
        }

        return $counts;
    }

    /** @return array<string,array{currency:string,scale:int,sides:array<string,Unit>,outcomes:array<string,array<string,Bucket>>}> */
    public function comparison(): array
    {
        $comparison = [];
        foreach ($this->units as $unit) {
            $key = $unit['currency'].':'.$unit['scale'];
            $comparison[$key] ??= ['currency' => $unit['currency'], 'scale' => $unit['scale'], 'sides' => [], 'outcomes' => []];
            $comparison[$key]['sides'][$unit['side']] = $unit;
        }
        foreach ($this->outcomes as $key => $bucket) {
            [$side, $currency, $scale, $label] = explode(':', $key);
            $comparison[$currency.':'.$scale]['outcomes'][$label][$side] = $bucket;
        }
        ksort($comparison);

        return $comparison;
    }
}
