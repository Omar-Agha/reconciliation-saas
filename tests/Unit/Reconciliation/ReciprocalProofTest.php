<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Matching\CandidateProof;
use App\Modules\Reconciliation\Matching\ExactReferenceV1;
use App\Modules\Reconciliation\Matching\FindingOutcome;
use App\Modules\Reconciliation\Matching\MatchingRecord;
use App\Modules\Reconciliation\Matching\SearchState;
use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Runs\RunSide;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Money\ResolvedCurrency;

it('agrees with an isolated-component oracle for every labeled three-by-three structural graph', function (): void {
    $policy = new MatchingPolicy(8);
    $evaluator = new ExactReferenceV1;
    $unit = new ResolvedCurrency('USD', 2, 1);
    $records = [];
    foreach ([0, 1, 2, 3, 4, 5] as $i) {
        $records[$i] = new MatchingRecord($i, $i < 3 ? RunSide::Left : RunSide::Right,
            Money::fromMinorUnits($i === 5 ? 7 : 6, $unit), '2026-09-17', TransactionDirection::Credit, 'key', false, false, true);
    }
    for ($mask = 0; $mask < 512; $mask++) {
        $adjacent = array_fill(0, 6, []);
        for ($edge = 0; $edge < 9; $edge++) {
            if (($mask & (1 << $edge)) !== 0) {
                $a = intdiv($edge, 3);
                $b = 3 + $edge % 3;
                $adjacent[$a][] = $b;
                $adjacent[$b][] = $a;
            }
        }
        foreach ([[0, 1, 2], [2, 1, 0]] as $order) {
            foreach ($order as $a) {
                $component = [$a];
                for ($i = 0; $i < count($component); $i++) {
                    $component = array_values(array_unique([...$component, ...$adjacent[$component[$i]]]));
                }
                $expected = match (count($component)) {
                    1 => FindingOutcome::Unmatched,
                    2 => in_array(5, $component, true) ? FindingOutcome::Discrepancy : FindingOutcome::Proposal,
                    default => FindingOutcome::Ambiguous,
                };
                $b = $adjacent[$a][0] ?? null;
                $evidence = new CandidateProof(SearchState::Complete, count($adjacent[$a]), array_reverse($adjacent[$a]), 0);
                $opposite = $b === null ? null : new CandidateProof(SearchState::Complete, count($adjacent[$b]), $adjacent[$b], 0);
                $actual = $evaluator->evaluate($policy, $records[$a], $evidence, $b === null ? null : $records[$b], $opposite);
                if ($actual['outcome'] !== $expected) {
                    throw new RuntimeException("Unexpected finding for graph {$mask}, endpoint {$a}.");
                }
            }
        }
    }
    expect(true)->toBeTrue();
});
