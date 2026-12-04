<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Enums;

enum NormalizationFailure: string
{
    case PreparedContract = 'prepared_contract';
    case NormalizerUnavailable = 'normalizer_unavailable';
    case CatalogUnavailable = 'catalog_unavailable';
    case RetryExhausted = 'retry_exhausted';
}
