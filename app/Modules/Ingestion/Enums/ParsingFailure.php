<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum ParsingFailure: string
{
    case InvalidEncoding = 'parse_invalid_encoding';
    case Malformed = 'parse_malformed';
    case Unsupported = 'parse_unsupported';
    case VersionUnavailable = 'parse_version_unavailable';
    case WorksheetRequired = 'parse_worksheet_required';
    case FormulaHeader = 'parse_formula_header';
    case Limit = 'parse_limit';
    case Infrastructure = 'parse_infrastructure';

    public function message(): string
    {
        return match ($this) {
            self::InvalidEncoding => __('The source file contains unsupported text encoding.'),
            self::Malformed => __('The source file contains an invalid structure.'),
            self::VersionUnavailable => __('The required parser version is unavailable on the worker.'),
            self::Unsupported => __('The workbook uses an unsupported structure or feature.'),
            self::WorksheetRequired => __('Select an eligible worksheet explicitly.'),
            self::FormulaHeader => __('The selected header contains a formula.'),
            self::Limit => __('The source file exceeded a parsing limit.'),
            self::Infrastructure => __('Parsing could not finish due to an infrastructure error.'),
        };
    }
}
