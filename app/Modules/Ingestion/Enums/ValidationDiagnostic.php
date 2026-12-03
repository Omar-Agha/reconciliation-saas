<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum ValidationDiagnostic: string
{
    case MissingPosition = 'row.missing_position';
    case RequiredValue = 'row.required_value';
    case Formula = 'row.formula_not_supported';
    case SpreadsheetError = 'row.spreadsheet_error';
    case UnsupportedType = 'row.unsupported_type';
    case InvalidAmount = 'row.invalid_amount';
    case InvalidDate = 'row.invalid_date';
    case InvalidCurrency = 'row.invalid_currency';
    case InvalidDirection = 'row.invalid_direction';
    case ConflictingDirection = 'row.conflicting_direction';
    case ConflictingSides = 'row.conflicting_debit_credit';
    case InvalidIdentifier = 'row.invalid_identifier';
    case DuplicateIdentifier = 'row.repeated_source_identifier';
    case WidthMismatch = 'row.width_mismatch';
    case EmptyDataset = 'validation.empty_dataset';

    public function message(): string
    {
        return match ($this) {
            self::MissingPosition => __('The required source column is absent from this row.'),
            self::RequiredValue => __('The required source cell is empty.'),
            self::Formula => __('Map a literal source value or supply a corrected file. Formula results are excluded.'),
            self::SpreadsheetError => __('The mapped cell contains a spreadsheet error.'),
            self::UnsupportedType => __('The source cell type cannot supply this field.'),
            self::InvalidAmount => __('The amount does not match the configured decimal or sign rules.'),
            self::InvalidDate => __('The value does not specify a valid, unambiguous date or time in the selected format.'),
            self::InvalidCurrency => __('The currency must be a three-letter code.'),
            self::InvalidDirection => __('The direction must match an explicitly configured debit or credit code.'),
            self::ConflictingDirection => __('The direction conflicts with the configured sign convention.'),
            self::ConflictingSides => __('The debit and credit cells conflict with the selected pairing policy.'),
            self::InvalidIdentifier => __('Provide a textual identifier within the supported size and character limits.'),
            self::DuplicateIdentifier => __('This declared stable identifier occurs more than once in the file.'),
            self::WidthMismatch => __('This row has a different positional width from the header.'),
            self::EmptyDataset => __('At least one data row is required before preparation.'),
        };
    }

    public function severity(): string
    {
        return $this === self::WidthMismatch ? 'warning' : 'error';
    }
}
