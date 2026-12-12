<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Matching;

enum CompetitorBlocker: int
{
    case Ineligible = 1;
    case Allocated = 2;
    case AmbiguousReference = 4;
    case OutsideReportingScope = 8;
}
