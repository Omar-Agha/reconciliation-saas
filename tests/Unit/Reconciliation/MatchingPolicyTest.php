<?php

declare(strict_types=1);

use App\Modules\Reconciliation\Policy\MatchingPolicy;
use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use App\Modules\Transactions\Enums\TransactionDirection as Direction;

it('represents a closed reference-only policy with ordered directions and exact dates by default', function (): void {
    $policy = MatchingPolicy::fromInput(['direction_pairs' => ['credit_debit', 'debit_debit']]);
    expect($policy->attributes())->toBe([
        'policy_schema_version' => 1,
        'strategy_code' => 'exact_shared_reference',
        'strategy_version' => 1,
        'amount_basis' => 'exact_primary',
        'unit_policy' => 'same_currency_and_scale',
        'reference_policy' => 'exact_bytes',
        'cardinality' => 'one_to_one',
        'direction_mask' => 5,
        'max_forward_days' => 0,
    ])->and($policy->allowsDirections(Direction::Credit, Direction::Debit))->toBeTrue()
        ->and($policy->allowsDirections(Direction::Debit, Direction::Credit))->toBeFalse()
        ->and($policy->allowsCivilDates('2026-10-10', '2026-10-10'))->toBeTrue()
        ->and($policy->allowsCivilDates('2026-10-10', '2026-10-11'))->toBeFalse();
});

it('permits only configured forward calendar days', function (int $days): void {
    $policy = MatchingPolicy::fromInput(['direction_pairs' => ['credit_credit'], 'max_forward_days' => $days]);
    $anchor = '2028-02-28';
    $dates = ['2028-02-28', '2028-02-29', '2028-03-01', '2028-03-02', '2028-03-03'];
    expect($policy->allowsCivilDates($anchor, $dates[$days]))->toBeTrue()
        ->and($policy->allowsCivilDates($anchor, $dates[$days + 1]))->toBeFalse()
        ->and($policy->allowsCivilDates($anchor, '2028-02-27'))->toBeFalse();
})->with([0, 1, 2, 3]);

it('rejects invalid typed constructor values and unknown purposes', function (): void {
    expect(fn () => new MatchingPolicy(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new MatchingPolicy(16))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new MatchingPolicy(8, 4))->toThrow(InvalidArgumentException::class)
        ->and(ReconciliationPurpose::tryFrom('customer_purpose'))->toBeNull();
});
