<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Money;

/** SIX ISO 4217 List One, publication 2026-09-17. See docs/TRANSACTIONS.md for provenance. */
final class CurrencyCatalogV1
{
    public const EDITION = 1;

    private const FROM = '2026-09-17';

    public const PERIODS = [
        'AED' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'AUD' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'BHD' => [['from' => self::FROM, 'until' => null, 'scale' => 3]],
        'CAD' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'CHF' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'EGP' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'EUR' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'GBP' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'IQD' => [['from' => self::FROM, 'until' => null, 'scale' => 3]],
        'JOD' => [['from' => self::FROM, 'until' => null, 'scale' => 3]],
        'JPY' => [['from' => self::FROM, 'until' => null, 'scale' => 0]],
        'KWD' => [['from' => self::FROM, 'until' => null, 'scale' => 3]],
        'OMR' => [['from' => self::FROM, 'until' => null, 'scale' => 3]],
        'QAR' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'SAR' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'TRY' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
        'USD' => [['from' => self::FROM, 'until' => null, 'scale' => 2]],
    ];
}
