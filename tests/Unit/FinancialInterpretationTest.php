<?php

declare(strict_types=1);

use App\Modules\Ingestion\Validation\ExactDecimal;
use App\Modules\Ingestion\Validation\FinancialDates;
use App\Modules\Ingestion\Validation\FinancialRowValidator;
use Tests\TestCase;

uses(TestCase::class);

it('interprets decimal and grouping syntax without approximating any digits', function (): void {
    $comma = new ExactDecimal(',', '.');
    $point = new ExactDecimal('.', ',');
    expect($comma->text('-001.234.567,000000000000000001'))->toBe('-001234567.000000000000000001')
        ->and($point->text('+1,002.0300'))->toBe('+1002.0300')
        ->and($point->text(' 1.00'))->toBeNull()->and($comma->text('1.2345,50'))->toBeNull()
        ->and($comma->text('1,2.50'))->toBeNull()->and($point->text('1e3'))->toBeNull()
        ->and($point->text('123,45'))->toBeNull()->and($point->text('123.'))->toBeNull()
        ->and(ExactDecimal::xlsx('9007199254740993'))->toBe('9007199254740993')
        ->and(ExactDecimal::xlsx('0.1000000000000000001'))->toBe('0.1000000000000000001')
        ->and(ExactDecimal::xlsx('-1.2300e+2'))->toBe('-123.00')
        ->and(ExactDecimal::xlsx('1E-4'))->toBe('0.0001')->and(ExactDecimal::xlsx('1e9999'))->toBeNull()
        ->and($point->text(str_repeat('9', 128)))->toBe(str_repeat('9', 128))
        ->and($point->text(str_repeat('9', 129)))->toBeNull()
        ->and(ExactDecimal::xlsx('1E+128'))->toBe('1'.str_repeat('0', 128))
        ->and(ExactDecimal::xlsx('1E-128'))->toBe('0.'.str_repeat('0', 127).'1')
        ->and(ExactDecimal::xlsx('1E+129'))->toBeNull();
});

it('interprets exact calendar dates, offset timestamps and captured timezone transitions', function (): void {
    $dayFirst = new FinancialDates('d/m/Y', null);
    $monthFirst = new FinancialDates('m/d/Y', null);
    $offset = new FinancialDates('Y-m-d\TH:i:sP', null);
    $local = new FinancialDates('Y-m-d H:i:s', null, FinancialDates::captureTimezone('America/New_York'));
    expect($dayFirst->interpret('03/04/2024', 'text'))->toBe(['kind' => 'date', 'value' => '2024-04-03'])
        ->and($monthFirst->interpret('03/04/2024', 'text'))->toBe(['kind' => 'date', 'value' => '2024-03-04'])
        ->and($monthFirst->interpret('02/29/2023', 'text'))->toBeNull()
        ->and($dayFirst->interpret('3/04/2024', 'text'))->toBeNull()
        ->and($offset->interpret('2024-01-01T04:30:00+05:30', 'date_text'))->toBe([
            'kind' => 'timestamp', 'value' => '2023-12-31T23:00:00Z', 'offset_seconds' => 19800,
        ])
        ->and($offset->interpret('2024-01-01T02:00:60Z', 'date_text'))->toBeNull()
        ->and($local->interpret('2024-03-10 02:30:00', 'text'))->toBeNull()
        ->and($local->interpret('2024-11-03 01:30:00', 'text'))->toBeNull()
        ->and($local->interpret('2024-03-10 03:30:00', 'text'))->toBe([
            'kind' => 'timestamp', 'value' => '2024-03-10T07:30:00Z', 'offset_seconds' => -14400,
        ]);
});

it('interprets whole-day Excel serials and rejects the fictitious leap day and fractions', function (): void {
    $excel = new FinancialDates('excel_serial', '1900');
    $mac = new FinancialDates('excel_serial', '1904');
    expect($excel->interpret('1', 'number')['value'])->toBe('1900-01-01')
        ->and($excel->interpret('59', 'date_number')['value'])->toBe('1900-02-28')
        ->and($excel->interpret('60.00', 'date_number'))->toBeNull()
        ->and($excel->interpret('61.0', 'date_number')['value'])->toBe('1900-03-01')
        ->and($excel->interpret('61.25', 'date_number'))->toBeNull()
        ->and($excel->interpret('0', 'number'))->toBeNull()
        ->and($excel->interpret('2958465', 'number')['value'])->toBe('9999-12-31')
        ->and($excel->interpret('2958466', 'number'))->toBeNull()
        ->and($mac->interpret('0', 'number')['value'])->toBe('1904-01-01')
        ->and($mac->interpret('2957003', 'number')['value'])->toBe('9999-12-31')
        ->and($mac->interpret('12', 'text'))->toBeNull();
});

it('validates amount modes and preserves exact optional identifiers', function (): void {
    $base = ['date_format' => 'Y-m-d', 'date_system' => null, 'decimal_separator' => '.', 'grouping_separator' => null,
        'header_width' => 5, 'currency' => 'USD'];
    $cells = static fn (array $columns): array => array_map(static fn (int $position, ?string $value): array => [
        'column' => $position, 'type' => $value === null || $value === '' ? 'empty' : 'text', 'value' => $value,
    ], array_keys($columns), array_values($columns));

    $signed = new FinancialRowValidator(['transaction_date' => 1, 'amount' => 2, 'direction' => 3, 'external_id' => 4, 'currency' => 5],
        $base + ['amount_mode' => 'signed', 'positive_direction' => 'credit', 'debit_code' => 'D', 'credit_code' => 'C']);
    $valid = $signed->interpret($cells([1 => '2024-01-01', 2 => '-0.0001000000000000000001', 3 => 'D', 4 => '00000', 5 => 'eur']));
    expect($valid['errors'])->toBe(0)->and($valid['values']['amount'])->toBe('-0.0001000000000000000001')
        ->and($valid['values']['external_id'])->toBe('00000')->and($valid['values']['currency'])->toBe('EUR')
        ->and($valid['values']['direction'])->toBe('debit');
    $contradiction = $signed->interpret($cells([1 => '2024-01-01', 2 => '-1.000', 3 => 'C', 5 => 'EU12']));
    expect(array_column($contradiction['issues'], 'code'))->toBe(['row.invalid_currency', 'row.conflicting_direction']);
    $zero = $signed->interpret($cells([1 => '2024-01-01', 2 => '-0.0000', 4 => '00000', 5 => 'usd']));
    expect($zero['values'])->not->toHaveKey('direction')
        ->and($zero['values']['amount'])->toBe('-0.0000')
        ->and($zero['errors'])->toBe(0)
        ->and($signed->interpret($cells([1 => '2024-01-01', 2 => '-0.0000', 4 => '00000', 5 => 'usd'])))->toBe($zero);

    $unsigned = new FinancialRowValidator(['transaction_date' => 1, 'amount' => 2, 'direction' => 3],
        $base + ['amount_mode' => 'unsigned', 'debit_code' => 'D', 'credit_code' => 'C']);
    expect($unsigned->interpret($cells([1 => '2024-01-01', 2 => '-0', 3 => 'D']))['issues'][0]['code'])->toBe('row.invalid_amount')
        ->and($unsigned->interpret($cells([1 => '2024-01-01', 2 => '1.000', 3 => 'C']))['values']['direction'])->toBe('credit');

    $paired = new FinancialRowValidator(['transaction_date' => 1, 'debit' => 2, 'credit' => 3],
        $base + ['amount_mode' => 'paired', 'pair_policy' => 'one_nonzero']);
    expect($paired->interpret($cells([1 => '2024-01-01', 2 => '000.00', 3 => '+2.300']))['values']['amount'])->toBe('+2.300')
        ->and($paired->interpret($cells([1 => '2024-01-01', 2 => '1', 3 => '2']))['issues'][0]['code'])->toBe('row.conflicting_debit_credit');
});

it('keeps absent required cells and explicit empties distinct', function (): void {
    $validator = new FinancialRowValidator(['transaction_date' => 1, 'amount' => 2, 'currency' => 3], [
        'date_format' => 'Y-m-d', 'date_system' => null, 'decimal_separator' => '.', 'grouping_separator' => null,
        'header_width' => 3, 'amount_mode' => 'signed', 'positive_direction' => 'credit',
    ]);
    $result = $validator->interpret([['column' => 1, 'type' => 'empty', 'value' => ''], ['column' => 3, 'type' => 'text', 'value' => 'USD']]);
    expect(array_column($result['issues'], 'code'))->toBe(['row.required_value', 'row.missing_position']);
});
