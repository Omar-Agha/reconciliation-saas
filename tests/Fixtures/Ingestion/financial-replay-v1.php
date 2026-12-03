<?php

declare(strict_types=1);

$cell = static fn (int $column, ?string $value, string $type = 'text'): array => compact('column', 'type', 'value');
$date = static fn (string $value): array => ['kind' => 'date', 'value' => $value];
$timestamp = static fn (string $value, int $offset): array => ['kind' => 'timestamp', 'value' => $value, 'offset_seconds' => $offset];
$issue = static fn (string $code, ?string $field, ?int $column, string $severity = 'error'): array => compact('code', 'severity', 'field', 'column');
$result = static fn (array $values, array $issues = [], int $errors = 0, int $warnings = 0): array => compact('values', 'issues', 'errors', 'warnings');
$base = ['decimal_separator' => '.', 'grouping_separator' => null, 'date_format' => 'Y-m-d', 'date_system' => null,
    'header_width' => 2, 'currency' => 'USD', 'amount_mode' => 'signed', 'positive_direction' => 'credit'];
$signed = ['transaction_date' => 1, 'amount' => 2];
$unsigned = $signed + ['direction' => 3];
$paired = ['transaction_date' => 1, 'debit' => 2, 'credit' => 3];
$unsignedSettings = ['amount_mode' => 'unsigned', 'debit_code' => 'D', 'credit_code' => 'C', 'decimal_separator' => ',',
    'grouping_separator' => '.', 'header_width' => 3] + $base;
$transitionSettings = ['date_format' => 'Y-m-d H:i:s', 'timezone_transitions' => [
    ['at' => 1700000000, 'offset' => -18000], ['at' => 1710054000, 'offset' => -14400], ['at' => 1730613600, 'offset' => -18000],
]] + $base;

return [
    'exact XLSX numeric lexemes and optional financial fields' => [
        $signed + ['currency' => 3, 'external_id' => 4, 'gross' => 5, 'fee' => 6, 'net' => 7, 'reference' => 8, 'description' => 9],
        ['header_width' => 9] + $base,
        [$cell(1, '2024-01-02'), $cell(2, '-9007199254740993.0500', 'number'), $cell(3, 'eur'), $cell(4, '000001', 'shared_string'),
            $cell(5, '1.2300E+2', 'number'), $cell(6, '+0.1000000000000000001'), $cell(7, '122.9000'), $cell(8, ' 0004 '), $cell(9, 'sample')], false,
        $result(['transaction_date' => $date('2024-01-02'), 'amount' => '-9007199254740993.0500', 'currency' => 'EUR', 'external_id' => '000001',
            'gross' => '123.00', 'fee' => '+0.1000000000000000001', 'net' => '122.9000', 'reference' => ' 0004 ', 'description' => 'sample', 'direction' => 'debit']),
    ],
    'signed negative zero keeps its sign without inferring direction' => [
        $signed, $base, [$cell(1, '2024-01-02'), $cell(2, '-0.0000')], false,
        $result(['transaction_date' => $date('2024-01-02'), 'amount' => '-0.0000', 'currency' => 'USD']),
    ],
    'signed zero keeps explicitly mapped direction' => [
        $unsigned, ['debit_code' => 'D', 'credit_code' => 'C', 'header_width' => 3] + $base,
        [$cell(1, '2024-01-02'), $cell(2, '+0.00'), $cell(3, 'D')], false,
        $result(['transaction_date' => $date('2024-01-02'), 'amount' => '+0.00', 'direction' => 'debit', 'currency' => 'USD']),
    ],
    'unsigned grouped amount and explicit direction' => [
        $unsigned, $unsignedSettings, [$cell(1, '2024-01-02'), $cell(2, '1.234,0500'), $cell(3, 'C')], false,
        $result(['transaction_date' => $date('2024-01-02'), 'amount' => '1234.0500', 'direction' => 'credit', 'currency' => 'USD']),
    ],
    'unsigned negative zero is blocking' => [
        $unsigned, $unsignedSettings, [$cell(1, '2024-01-02'), $cell(2, '-0,000'), $cell(3, 'D')], false,
        $result(['transaction_date' => $date('2024-01-02'), 'direction' => 'debit', 'currency' => 'USD'], [$issue('row.invalid_amount', 'amount', 2)], 1),
    ],
    'paired sides and the 1900 epoch' => [
        $paired, ['amount_mode' => 'paired', 'pair_policy' => 'one_nonzero', 'date_format' => 'excel_serial', 'date_system' => '1900', 'header_width' => 3] + $base,
        [$cell(1, '61.0', 'date_number'), $cell(2, '000.00'), $cell(3, '+2.300')], false,
        $result(['transaction_date' => $date('1900-03-01'), 'debit' => '000.00', 'credit' => '+2.300', 'currency' => 'USD', 'direction' => 'credit', 'amount' => '+2.300']),
    ],
    'one populated zero, empty opposite side and the 1904 epoch' => [
        $paired, ['amount_mode' => 'paired', 'pair_policy' => 'one_populated', 'date_format' => 'excel_serial', 'date_system' => '1904', 'header_width' => 3] + $base,
        [$cell(1, '0', 'number'), $cell(2, '0.00'), $cell(3, '', 'empty')], false,
        $result(['transaction_date' => $date('1904-01-01'), 'debit' => '0.00', 'currency' => 'USD', 'direction' => 'debit', 'amount' => '0.00']),
    ],
    'explicit offset and UTC day rollover' => [
        $signed, ['date_format' => 'Y-m-d\TH:i:sP'] + $base,
        [$cell(1, '2024-01-01T04:30:00+05:30', 'date_text'), $cell(2, '1.00')], false,
        $result(['transaction_date' => $timestamp('2023-12-31T23:00:00Z', 19800), 'amount' => '1.00', 'currency' => 'USD', 'direction' => 'credit']),
    ],
    'pinned local transition' => [
        $signed, $transitionSettings, [$cell(1, '2024-03-10 03:30:00'), $cell(2, '1.00')], false,
        $result(['transaction_date' => $timestamp('2024-03-10T07:30:00Z', -14400), 'amount' => '1.00', 'currency' => 'USD', 'direction' => 'credit']),
    ],
    'pinned local fold is blocking' => [
        $signed, $transitionSettings, [$cell(1, '2024-11-03 01:30:00'), $cell(2, '1.00')], false,
        $result(['amount' => '1.00', 'currency' => 'USD', 'direction' => 'credit'], [$issue('row.invalid_date', 'transaction_date', 1)], 1),
    ],
    'missing, empty, formula, error, repeated ID and width warning' => [
        $signed + ['gross' => 3, 'fee' => 4, 'external_id' => 5, 'description' => 6], ['header_width' => 7] + $base,
        [$cell(2, '', 'empty'), $cell(3, null, 'formula'), $cell(4, '#N/A', 'error'), $cell(5, '000001'), $cell(6, '', 'empty')], true,
        $result(['external_id' => '000001', 'currency' => 'USD'], [$issue('row.missing_position', 'transaction_date', 1),
            $issue('row.required_value', 'amount', 2), $issue('row.formula_not_supported', 'gross', 3), $issue('row.spreadsheet_error', 'fee', 4),
            $issue('row.repeated_source_identifier', 'external_id', 5), $issue('row.width_mismatch', null, null, 'warning')], 5, 1),
    ],
];
