<?php

declare(strict_types=1);

use App\Modules\Transactions\Enums\NormalizationFailure;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Enums\TransactionIdentityMode;
use App\Modules\Transactions\Money\CurrencyCatalog;
use App\Modules\Transactions\Money\Money;
use App\Modules\Transactions\Normalization\FinancialComparisonV1;
use App\Modules\Transactions\Normalization\FinancialFacts;
use App\Modules\Transactions\Normalization\NormalizationException;
use App\Modules\Transactions\Normalization\NormalizationRules;
use App\Modules\Transactions\Normalization\NormalizedCandidate;
use App\Modules\Transactions\Normalization\NormalizerV1;
use App\Modules\Transactions\Normalization\NormalizerVersions;
use App\Modules\Transactions\Normalization\PreparedPin;
use App\Modules\Transactions\Normalization\PreparedRow;
use App\Modules\Transactions\Normalization\RowRejection;

function phase33Row(array $values = [], array $issues = []): PreparedRow
{
    return new PreparedRow(new PreparedPin(1, 2, 3, 4, 5, 1), 6, 2, $values + [
        'transaction_date' => ['kind' => 'date', 'value' => '2026-09-17'],
        'amount' => '150.2500', 'currency' => 'USD', 'direction' => 'credit', 'external_id' => ' 001 ',
    ], $issues);
}

it('converts exact primary values without deriving direction or losing key identity', function (string $code, string $value, int $units): void {
    $rules = new NormalizerV1(new CurrencyCatalog);
    $row = phase33Row(['currency' => $code, 'amount' => $value, 'direction' => 'debit']);
    $stable = $rules->normalize($row, TransactionIdentityMode::StableExternal, 1);
    $untrusted = $rules->normalize($row, TransactionIdentityMode::RowOnly, 1);
    expect($stable->facts->magnitude->minorUnits())->toBe($units)
        ->and($stable->facts->direction)->toBe(TransactionDirection::Debit)
        ->and($stable->trustedKey)->toBe(' 001 ')
        ->and($untrusted->trustedKey)->toBeNull()
        ->and($stable->facts->instant)->toBeNull()
        ->and($stable->offsetSeconds)->toBeNull();
})->with([
    ['USD', '-150.2500', 15025], ['JPY', '150.000', 150], ['KWD', '150.125', 150125],
    ['USD', '-92233720368547758.07', PHP_INT_MAX], ['USD', '-0.0000', 0],
]);

it('preserves historical civil dates and independently signed optional amounts', function (): void {
    $values = ['transaction_date' => ['kind' => 'timestamp', 'value' => '2026-09-16T18:45:00Z', 'offset_seconds' => 19800],
        'amount' => '-0.000', 'currency' => 'USD', 'gross' => '3.10', 'fee' => '-1.2500', 'net' => '-9.91'];
    $row = new PreparedRow(new PreparedPin(1, 2, 3, 4, 5, 1), 6, 2, $values);
    $original = date_default_timezone_get();
    try {
        date_default_timezone_set('Pacific/Honolulu');
        $valid = (new NormalizerV1(new CurrencyCatalog))->normalize($row, TransactionIdentityMode::StableExternal, 1);

        expect($valid->facts->civilDate)->toBe('2026-09-17')
            ->and($valid->facts->instant)->toBe('2026-09-16T18:45:00Z')
            ->and($valid->offsetSeconds)->toBe(19800)
            ->and($valid->facts->magnitude->isZero())->toBeTrue()
            ->and($valid->facts->direction)->toBeNull()
            ->and($valid->trustedKey)->toBeNull()
            ->and(array_map(fn (Money $value) => $value->minorUnits(), $valid->facts->components))->toBe(['gross' => 310, 'fee' => -125, 'net' => -991]);
    } finally {
        date_default_timezone_set($original);
    }
});

it('produces safe policy rejections and retains only a trusted key', function (array $change, string $reason): void {
    $rules = new NormalizerV1(new CurrencyCatalog);
    $row = phase33Row($change);
    expect($rules->normalize($row, TransactionIdentityMode::StableExternal, 1))
        ->toEqual(new RowRejection($reason, ' 001 '))
        ->and($rules->normalize($row, TransactionIdentityMode::RowOnly, 1))
        ->toEqual(new RowRejection($reason, null));
})->with([
    [['amount' => '150.251'], 'excess_precision'],
    [['amount' => '-92233720368547758.08'], 'amount_out_of_range'],
    [['currency' => 'JPY', 'amount' => '1.50'], 'excess_precision'],
    [['fee' => '92233720368547758.08'], 'fee_amount_out_of_range'],
    [['net' => '1.001'], 'net_excess_precision'],
    [['gross' => '-92233720368547758.08'], 'gross_amount_out_of_range'],
    [['currency' => 'BTC'], 'unsupported_currency'],
    [['currency' => 'SYP'], 'unsupported_currency'],
    [['transaction_date' => ['kind' => 'date', 'value' => '2026-09-16']], 'unsupported_currency_history'],
]);

it('fails closed on malformed Prepared data, blocking diagnostics and unavailable pinned catalogs', function (): void {
    $rules = new NormalizerV1(new CurrencyCatalog);

    foreach ([
        phase33Row(['amount' => '1e2']), phase33Row(['fee' => '1,2']), phase33Row(['currency' => 'usd']),
        phase33Row(['direction' => null]), phase33Row(['external_id' => "\tprivate"]),
        phase33Row(['external_id' => str_repeat("\u{00E9}", 128)]),
        phase33Row(['transaction_date' => ['kind' => 'timestamp', 'value' => '2026-09-17T00:00:00Z']]),
        phase33Row(issues: [['severity' => 'error', 'code' => 'blocking', 'field' => null, 'column' => null]]),
    ] as $row) {
        expect(fn () => $rules->normalize($row, TransactionIdentityMode::StableExternal, 1))
            ->toThrow(NormalizationException::class, NormalizationFailure::PreparedContract->value);
    }

    expect(fn () => $rules->normalize(phase33Row(['currency' => 'SYP']), TransactionIdentityMode::StableExternal, 255))
        ->toThrow(NormalizationException::class, NormalizationFailure::CatalogUnavailable->value)
        ->and($rules->normalize(phase33Row(['external_id' => str_repeat("\u{00E9}", 127).'x']), TransactionIdentityMode::StableExternal, 1)->trustedKey)
        ->toBe(str_repeat("\u{00E9}", 127).'x');
});

it('resolves pinned rule versions independently from the current version and pinned catalog', function (): void {
    $catalog = new CurrencyCatalog([7 => ['USD' => [['from' => '2026-01-01', 'until' => null, 'scale' => 3]]]]);
    $one = new NormalizerV1($catalog);
    $alternate = new class implements NormalizationRules
    {
        public function normalize(PreparedRow $row, TransactionIdentityMode $identityMode, int $catalogEdition): NormalizedCandidate|RowRejection
        {
            return new RowRejection('excess_precision', null);
        }

        public function differences(FinancialFacts $canonicalWithHistory, FinancialFacts $candidate): array
        {
            return ['date_mismatch'];
        }
    };
    $versions = new NormalizerVersions($one, [2 => $alternate], currentVersion: 2);
    $row = phase33Row();

    expect($versions->resolve(1)->normalize($row, TransactionIdentityMode::RowOnly, 1)->facts->magnitude->minorUnits())->toBe(15025)
        ->and($versions->resolve(1)->normalize($row, TransactionIdentityMode::RowOnly, 7)->facts->magnitude->minorUnits())->toBe(150250)
        ->and($versions->resolve($versions->currentVersion))->toBe($alternate)
        ->and(fn () => $versions->resolve(99))->toThrow(NormalizationException::class, NormalizationFailure::NormalizerUnavailable->value);
});

it('compares currency and scale before amounts and reports independently comparable facts', function (): void {
    $catalog = new CurrencyCatalog([7 => ['USD' => [['from' => '2026-01-01', 'until' => null, 'scale' => 3]]]]);
    $usd = $catalog->resolve(1, 'USD', '2026-09-17');
    $eur = $catalog->resolve(1, 'EUR', '2026-09-17');
    $newScale = $catalog->resolve(7, 'USD', '2026-09-17');
    $comparison = new FinancialComparisonV1;
    $previous = new FinancialFacts(Money::fromMinorUnits(100, $usd), '2026-09-17', TransactionDirection::Credit, '2026-09-16T23:00:00Z', [
        'gross' => Money::fromMinorUnits(2, $usd), 'fee' => Money::fromMinorUnits(-1, $usd), 'net' => Money::fromMinorUnits(3, $usd),
    ]);
    $changed = new FinancialFacts(Money::fromMinorUnits(101, $usd), '2026-09-18', TransactionDirection::Debit, '2026-09-17T23:00:00Z', [
        'gross' => Money::fromMinorUnits(3, $usd), 'fee' => Money::fromMinorUnits(1, $usd), 'net' => Money::fromMinorUnits(4, $usd),
    ]);

    expect($comparison->differences($previous, $changed))->toBe([
        'primary_amount_mismatch', 'direction_mismatch', 'date_mismatch', 'instant_mismatch', 'gross_mismatch', 'fee_mismatch', 'net_mismatch',
    ])->and($comparison->differences($previous, new FinancialFacts(Money::fromMinorUnits(100, $eur), '2026-09-17', TransactionDirection::Credit)))
        ->toBe(['currency_mismatch'])
        ->and($comparison->differences($previous, new FinancialFacts(Money::fromMinorUnits(100, $newScale), '2026-09-17', TransactionDirection::Credit)))
        ->toBe(['scale_mismatch'])
        ->and($comparison->differences($previous, new FinancialFacts(Money::fromMinorUnits(100, $usd), '2026-09-17', TransactionDirection::Credit)))
        ->toBe([])
        ->and($comparison->differences($previous, new FinancialFacts(Money::fromMinorUnits(100, $usd), '2026-09-18', TransactionDirection::Credit, $previous->instant)))
        ->toBe(['date_mismatch']);
});
