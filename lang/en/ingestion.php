<?php

declare(strict_types=1);

return [
    'mapping' => [
        'invalid_configuration' => 'Supply column bindings and interpretation settings.',
        'invalid_position' => 'Every mapped position must exist in the published structure.',
        'conflicting_bindings' => 'Assign each source column to a single field.',
        'required_date' => 'Map a transaction date column.',
        'invalid_settings' => 'The mapping contains an unsupported interpretation setting.',
        'invalid_override' => 'Only fixed currency and timezone values may be supplied for this batch.',
        'missing_source_currency' => 'Set a source currency or choose an explicit fixed code.',
        'missing_source_timezone' => 'Set a source timezone or choose an explicit timezone for this batch.',
        'invalid_date_format' => 'Choose a supported date format for this file.',
        'required_timezone' => 'Local timestamps require an explicit IANA timezone.',
        'conflicting_timezone' => 'Choose a local timestamp format to apply an IANA timezone.',
        'invalid_separators' => 'Choose different supported decimal and grouping separators.',
        'currency_resolution_required' => 'Map a currency column or confirm a fixed currency code.',
        'invalid_id_policy' => 'Map an external identifier before declaring it stable.',
        'invalid_paired_amount' => 'Map separate debit and credit columns and choose a pairing policy.',
        'invalid_amount' => 'Map an amount column and configure the required direction.',
        'sign_convention_required' => 'Choose how positive amounts indicate debit or credit in signed mode.',
        'invalid_direction_codes' => 'Specify distinct debit and credit codes for the direction column.',
        'direction_column_required' => 'Map a direction column before supplying direction codes.',
    ],
];
