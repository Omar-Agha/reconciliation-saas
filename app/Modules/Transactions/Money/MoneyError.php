<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Money;

enum MoneyError: string
{
    case UnsupportedCurrency = 'unsupported_currency';
    case UnsupportedCurrencyHistory = 'unsupported_currency_history';
    case CatalogUnavailable = 'catalog_unavailable';
    case InvalidCurrency = 'invalid_currency';
    case InvalidCivilDate = 'invalid_civil_date';
    case InvalidCatalogEdition = 'invalid_catalog_edition';
    case ExcessPrecision = 'excess_precision';
    case AmountOutOfRange = 'amount_out_of_range';
    case InvalidAmount = 'invalid_amount';
    case InvalidMoneyPayload = 'invalid_money_payload';
    case CurrencyMismatch = 'currency_mismatch';
    case ScaleMismatch = 'scale_mismatch';
    case ArithmeticOverflow = 'arithmetic_overflow';
}
