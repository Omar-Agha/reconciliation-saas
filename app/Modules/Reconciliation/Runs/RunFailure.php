<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

enum RunFailure: string
{
    case ScopeExceeded = 'scope_exceeded';
    case AvailabilityUnavailable = 'availability_unavailable';
}
