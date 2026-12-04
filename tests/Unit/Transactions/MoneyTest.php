<?php

declare(strict_types=1);

use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Money\MoneyError;
use App\Modules\Transactions\Money\MoneyException;
use App\Modules\Transactions\Money\ResolvedCurrency;

function phase31Currency(string $code = 'USD'): ResolvedCurrency
{
    return (new CurrencyCatalog)->resolve(1, $code, '2026-09-17');
}

it('converts interpreted decimal text and formats it at the effective scale', function (
    string $code, string $text, int $units, string $decimal,
): void {
    $money = Money::fromDecimal($text, phase31Currency($code));

    expect($money->currencyCode())->toBe($code)
        ->and($money->minorUnits())->toBe($units)
        ->and($money->toDecimal())->toBe($decimal)
        ->and($money->isZero())->toBe($units === 0);
})->with([
    ['USD', '150.25', 15025, '150.25'],
    ['USD', '150.2500', 15025, '150.25'],
    ['JPY', '150', 150, '150'],
    ['JPY', '150.00', 150, '150'],
    ['KWD', '150.125', 150125, '150.125'],
    ['USD', '+00005.1', 510, '5.10'],
    ['USD', '-00000.01', -1, '-0.01'],
    ['USD', '5', 500, '5.00'],
    ['USD', '-000.000', 0, '0.00'],
    ['JPY', '+0000.000', 0, '0'],
    ['USD', '90071992547409.93', 9007199254740993, '90071992547409.93'],
    ['USD', '092233720368547758.0700', PHP_INT_MAX, '92233720368547758.07'],
    ['USD', '-92233720368547758.07', -PHP_INT_MAX, '-92233720368547758.07'],
]);

it('rejects nonzero discarded precision at different scales', function (string $code, string $text): void {
    expect(fn () => Money::fromDecimal($text, phase31Currency($code)))
        ->toThrow(MoneyException::class, MoneyError::ExcessPrecision->value);
})->with([
    ['USD', '150.251'],
    ['USD', '-150.25000001'],
    ['JPY', '150.50'],
    ['KWD', '1.1001'],
]);

it('rejects raw, malformed or non-decimal input', function (string $text): void {
    expect(fn () => Money::fromDecimal($text, phase31Currency()))
        ->toThrow(MoneyException::class, MoneyError::InvalidAmount->value);
})->with(['', '+', '1.', '.5', '1e2', '1,200.00', ' 2.10', "1.00\n", '١.٠٠', 'INF', '1.2.3', '--1']);

it('rejects one minor unit beyond either bound before conversion', function (string $text): void {
    expect(fn () => Money::fromDecimal($text, phase31Currency()))
        ->toThrow(MoneyException::class, MoneyError::AmountOutOfRange->value);
})->with(['92233720368547758.08', '-92233720368547758.08', '999999999999999999999999999999']);

it('excludes PHP_INT_MIN from minor-unit construction', function (): void {
    expect(fn () => Money::fromMinorUnits(PHP_INT_MIN, phase31Currency()))
        ->toThrow(MoneyException::class, MoneyError::AmountOutOfRange->value);
});

it('checks integer results at both arithmetic boundaries', function (int $left, int $right, string $operation): void {
    $currency = phase31Currency();
    $first = Money::fromMinorUnits($left, $currency);
    $second = Money::fromMinorUnits($right, $currency);

    expect(fn () => $first->{$operation}($second))->toThrow(MoneyException::class, MoneyError::ArithmeticOverflow->value);
})->with([
    [PHP_INT_MAX, 1, 'add'],
    [-PHP_INT_MAX, -1, 'add'],
    [PHP_INT_MAX, -1, 'subtract'],
    [-PHP_INT_MAX, 1, 'subtract'],
    [1, -PHP_INT_MAX, 'subtract'],
    [-1, PHP_INT_MAX, 'subtract'],
]);

it('preserves integer arithmetic and cancellation across representative values', function (): void {
    $currency = phase31Currency();
    $zero = Money::fromMinorUnits(0, $currency);
    foreach ([-PHP_INT_MAX, -9007199254740993, -1, 0, 1, 9007199254740993, PHP_INT_MAX] as $units) {
        $money = Money::fromMinorUnits($units, $currency);

        expect($money->add($zero)->minorUnits())->toBe($units)
            ->and($zero->subtract($money)->minorUnits())->toBe(-$units)
            ->and($money->negate()->minorUnits())->toBe(-$units)
            ->and($money->magnitude()->minorUnits())->toBe($units < 0 ? -$units : $units)
            ->and($money->add($money->negate())->minorUnits())->toBe(0)
            ->and($money->subtract($money)->minorUnits())->toBe(0)
            ->and($money->compare($zero))->toBe($units <=> 0)
            ->and($money->equals($money->negate()->negate()))->toBeTrue();
    }

    $one = Money::fromMinorUnits(1, $currency);
    $beforeMaximum = Money::fromMinorUnits(PHP_INT_MAX - 1, $currency);
    expect($beforeMaximum->add($one)->minorUnits())->toBe(PHP_INT_MAX)
        ->and($beforeMaximum->negate()->subtract($one)->minorUnits())->toBe(-PHP_INT_MAX);
});

it('requires compatible currency and scale for comparison and arithmetic', function (): void {
    $catalog = new CurrencyCatalog([2 => [
        'USD' => [['from' => '2025-01-01', 'until' => null, 'scale' => 4]],
    ]]);
    $usd = Money::fromMinorUnits(500, phase31Currency());
    $eur = Money::fromMinorUnits(500, phase31Currency('EUR'));
    $scaleFour = Money::fromDecimal('0.0500', $catalog->resolve(2, 'USD', '2026-10-01'));

    expect($scaleFour->scale())->toBe(4)
        ->and($scaleFour->toDecimal())->toBe('0.0500')
        ->and($scaleFour->minorUnits())->toBe(500)
        ->and($usd->equals($eur))->toBeFalse()
        ->and($usd->equals($scaleFour))->toBeFalse();

    foreach (['compare', 'add', 'subtract'] as $operation) {
        expect(fn () => $usd->{$operation}($eur))->toThrow(MoneyException::class, MoneyError::CurrencyMismatch->value)
            ->and(fn () => $usd->{$operation}($scaleFour))->toThrow(MoneyException::class, MoneyError::ScaleMismatch->value);
    }
});

it('serializes and hydrates canonical signed integers as JSON strings', function (int $units): void {
    $currency = phase31Currency();
    $money = Money::fromMinorUnits($units, $currency);
    $payload = json_decode(json_encode($money, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

    expect($payload)->toBe(['minor_units' => (string) $units, 'currency' => 'USD', 'scale' => 2])
        ->and(Money::hydrate($payload, $currency)->equals($money))->toBeTrue();
})->with([PHP_INT_MAX, -PHP_INT_MAX, 9007199254740993, -9007199254740993, 0, -1, 1]);

it('rejects noncanonical minor-unit payloads without coercion', function (mixed $minorUnits): void {
    expect(fn () => Money::hydrate(['minor_units' => $minorUnits, 'currency' => 'USD', 'scale' => 2], phase31Currency()))
        ->toThrow(MoneyException::class, MoneyError::InvalidMoneyPayload->value);
})->with([[null], [1], [1.0], ['1e2'], ['-0'], ['+2'], ['012'], ['1.00'], [' 1'], ['']]);

it('validates persisted shape, compatibility and bound during hydration', function (): void {
    $currency = phase31Currency();
    $payload = ['minor_units' => '2', 'currency' => 'USD', 'scale' => 2];

    foreach ([[], [...$payload, 'scale' => '2'], $payload + ['unexpected' => true]] as $malformed) {
        expect(fn () => Money::hydrate($malformed, $currency))
            ->toThrow(MoneyException::class, MoneyError::InvalidMoneyPayload->value);
    }

    expect(fn () => Money::hydrate([...$payload, 'currency' => 'EUR'], $currency))
        ->toThrow(MoneyException::class, MoneyError::CurrencyMismatch->value)
        ->and(fn () => Money::hydrate([...$payload, 'scale' => 3], $currency))
        ->toThrow(MoneyException::class, MoneyError::ScaleMismatch->value);

    foreach (['9223372036854775808', '-9223372036854775808'] as $units) {
        expect(fn () => Money::hydrate([...$payload, 'minor_units' => $units], $currency))
            ->toThrow(MoneyException::class, MoneyError::AmountOutOfRange->value);
    }
});

it('exposes an enumerated safe reason without echoing the source amount', function (): void {
    try {
        Money::fromDecimal('sensitive raw amount', phase31Currency());
        $this->fail('An invalid amount must be rejected.');
    } catch (MoneyException $exception) {
        expect($exception->reason)->toBe(MoneyError::InvalidAmount)
            ->and($exception->getMessage())->toBe('invalid_amount');
    }
});
