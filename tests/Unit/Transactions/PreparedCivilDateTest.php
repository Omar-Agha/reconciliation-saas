<?php

declare(strict_types=1);

use App\Modules\Ingestion\Validation\FinancialEvaluators;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Money\MoneyError;
use App\Modules\Transactions\Money\MoneyException;
use App\Modules\Transactions\PreparedCivilDate;

it('converts historical evaluator output without changing the interpreted values or direction', function (): void {
    $golden = require __DIR__.'/../../Fixtures/Ingestion/financial-replay-v1.php';
    $catalog = new CurrencyCatalog([7 => [
        'USD' => [['from' => '2024-01-01', 'until' => null, 'scale' => 2]],
        'EUR' => [['from' => '2024-01-01', 'until' => null, 'scale' => 2]],
    ]]);

    $cases = [
        'exact XLSX numeric lexemes and optional financial fields' => ['2024-01-02', -900719925474099305],
        'signed negative zero keeps its sign without inferring direction' => ['2024-01-02', 0],
        'signed zero keeps explicitly mapped direction' => ['2024-01-02', 0],
        'unsigned grouped amount and explicit direction' => ['2024-01-02', 123405],
        'explicit offset and UTC day rollover' => ['2024-01-01', 100],
        'pinned local transition' => ['2024-03-10', 100],
    ];

    $originalZone = date_default_timezone_get();
    try {
        foreach (['Pacific/Honolulu', 'Pacific/Kiritimati'] as $zone) {
            date_default_timezone_set($zone);
            foreach ($cases as $name => [$expectedDate, $expectedUnits]) {
                [$bindings, $settings, $cells, $repeated, $expected] = $golden[$name];
                $evaluation = (new FinancialEvaluators)->resolve(1, $bindings, $settings)->interpret($cells, $repeated);
                $values = $evaluation['values'];
                $date = PreparedCivilDate::fromEvaluated($values['transaction_date']);
                $currency = $catalog->resolve(7, $values['currency'], $date);

                expect($date)->toBe($expectedDate)
                    ->and(Money::fromDecimal($values['amount'], $currency)->minorUnits())->toBe($expectedUnits)
                    ->and($evaluation)->toBe($expected);
            }
        }
    } finally {
        date_default_timezone_set($originalZone);
    }
});

it('uses historical offset seconds in either direction across the UTC date boundary', function (): void {
    expect(PreparedCivilDate::fromEvaluated(['kind' => 'timestamp', 'value' => '2026-09-17T00:00:10Z', 'offset_seconds' => -20]))
        ->toBe('2026-09-16')
        ->and(PreparedCivilDate::fromEvaluated(['kind' => 'timestamp', 'value' => '2026-09-16T23:59:50Z', 'offset_seconds' => 20]))
        ->toBe('2026-09-17')
        ->and(PreparedCivilDate::fromEvaluated(['kind' => 'date', 'value' => '2026-09-17']))
        ->toBe('2026-09-17');
});

it('rejects malformed temporal evidence with a safe reason', function (array $date): void {
    expect(fn () => PreparedCivilDate::fromEvaluated($date))->toThrow(MoneyException::class, MoneyError::InvalidCivilDate->value);
})->with([
    [[]],
    [['kind' => 'date', 'value' => 20260917]],
    [['kind' => 'date', 'value' => '2026-09-31']],
    [['kind' => 'date', 'value' => '2026-09-17', 'offset_seconds' => 1]],
    [['kind' => 'timestamp', 'value' => '2026-09-17T01:00:00Z']],
    [['kind' => 'timestamp', 'value' => "2026-09-17T01:00:00Z\0", 'offset_seconds' => 0]],
    [['kind' => 'timestamp', 'value' => '2026-09-17T24:00:00Z', 'offset_seconds' => 0]],
    [['kind' => 'timestamp', 'value' => '2026-09-17T01:00:00Z', 'offset_seconds' => 86400]],
    [['kind' => 'timestamp', 'value' => '9999-12-31T23:59:59Z', 'offset_seconds' => 1]],
    [['kind' => 'timestamp', 'value' => '0001-01-01T00:00:00Z', 'offset_seconds' => -1]],
]);
