<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Enums;

enum ObservationOutcome: string
{
    case Materialized = 'materialized';
    case Observed = 'observed';
    case Conflict = 'conflict';
    case Rejected = 'rejected';
}
