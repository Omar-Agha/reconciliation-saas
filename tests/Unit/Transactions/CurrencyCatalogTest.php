<?php

declare(strict_types=1);

use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\CurrencyCatalogV1;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Money\MoneyError;
use App\Modules\Transactions\Money\MoneyException;

it('resolves the 17 reviewed fiat currencies at the published edition floor', function (): void {
    $catalog = new CurrencyCatalog;
    $expected = [
        'AED' => 2, 'AUD' => 2, 'BHD' => 3, 'CAD' => 2, 'CHF' => 2, 'EGP' => 2, 'EUR' => 2, 'GBP' => 2,
        'IQD' => 3, 'JOD' => 3, 'JPY' => 0, 'KWD' => 3, 'OMR' => 3, 'QAR' => 2, 'SAR' => 2, 'TRY' => 2, 'USD' => 2,
    ];

    expect(array_keys(CurrencyCatalogV1::PERIODS))->toBe(array_keys($expected));
    foreach ($expected as $code => $scale) {
        $currency = $catalog->resolve(1, $code, '2026-09-17');

        expect($currency->code)->toBe($code)->and($currency->scale)->toBe($scale)->and($currency->catalogEdition)->toBe(1)
            ->and($catalog->resolve(1, $code, '2026-12-04')->scale)->toBe($scale)
            ->and(fn () => $catalog->resolve(1, $code, '2026-09-16'))
            ->toThrow(MoneyException::class, MoneyError::UnsupportedCurrencyHistory->value);
    }
});

it('rejects assets, excluded codes and withdrawn currencies without aliases', function (string $code): void {
    expect(fn () => (new CurrencyCatalog)->resolve(1, $code, '2026-12-04'))
        ->toThrow(MoneyException::class, MoneyError::UnsupportedCurrency->value);
})->with(['SYP', 'BTC', 'XAU', 'XTS', 'XXX', 'CLF', 'ZZZ', 'BGN', 'TRL']);

it('distinguishes invalid input, unsupported history and unavailable catalog editions', function (): void {
    $catalog = new CurrencyCatalog;
    expect(fn () => $catalog->resolve(9, 'USD', '2026-09-17'))
        ->toThrow(MoneyException::class, MoneyError::CatalogUnavailable->value)
        ->and(fn () => $catalog->resolve(0, 'USD', '2026-09-17'))
        ->toThrow(MoneyException::class, MoneyError::InvalidCatalogEdition->value)
        ->and(fn () => $catalog->resolve(1, 'usd', '2026-09-17'))
        ->toThrow(MoneyException::class, MoneyError::InvalidCurrency->value)
        ->and(fn () => $catalog->resolve(1, 'USD', '2024-02-29'))
        ->toThrow(MoneyException::class, MoneyError::UnsupportedCurrencyHistory->value);
});

it('validates the civil date exactly', function (string $date): void {
    expect(fn () => (new CurrencyCatalog)->resolve(1, 'USD', $date))
        ->toThrow(MoneyException::class, MoneyError::InvalidCivilDate->value);
})->with(['0000-01-01', '2026-02-29', '2026-9-17', '2026-04-31', '2026-09-17T00:00:00Z', "2026-09-17\n"]);

it('pins existing editions and resolves dated scale changes in a test-only edition', function (): void {
    $catalog = new CurrencyCatalog([
        2 => [
            'USD' => [
                ['from' => '2026-01-01', 'until' => '2026-11-01', 'scale' => 2],
                ['from' => '2026-12-01', 'until' => '2027-01-01', 'scale' => 4],
            ],
        ],
    ]);
    $old = $catalog->resolve(1, 'USD', '2026-12-04');
    $new = $catalog->resolve(2, 'USD', '2026-12-04');
    $before = $catalog->resolve(2, 'USD', '2026-10-31');

    expect($old->scale)->toBe(2)->and($old->catalogEdition)->toBe(1)
        ->and($new->scale)->toBe(4)->and($new->catalogEdition)->toBe(2)
        ->and($before->scale)->toBe(2)
        ->and($catalog->resolve(2, 'USD', '2026-12-01')->scale)->toBe(4)
        ->and(Money::fromDecimal('1.10', $old)->minorUnits())->toBe(110)
        ->and(Money::fromDecimal('1.10', $new)->minorUnits())->toBe(11000)
        ->and(Money::fromDecimal('1.10', $before)->equals(Money::fromDecimal('1.10', $old)))->toBeTrue()
        ->and(fn () => $catalog->resolve(2, 'USD', '2026-11-01'))
        ->toThrow(MoneyException::class, MoneyError::UnsupportedCurrencyHistory->value)
        ->and(fn () => $catalog->resolve(2, 'USD', '2027-01-01'))
        ->toThrow(MoneyException::class, MoneyError::UnsupportedCurrencyHistory->value)
        ->and(fn () => $catalog->resolve(2, 'EUR', '2026-12-04'))
        ->toThrow(MoneyException::class, MoneyError::UnsupportedCurrency->value);
});

it('prevents a test edition from shadowing a published edition', function (): void {
    expect(fn () => new CurrencyCatalog([1 => []]))->toThrow(LogicException::class);
});
