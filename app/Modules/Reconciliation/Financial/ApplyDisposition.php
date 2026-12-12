<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Financial;

enum ApplyDisposition: string
{
    case Accepted = 'accepted';
    case EligibilityChanged = 'eligibility_changed';
    case RequiredReferenceChanged = 'required_reference_changed';
    case AllocationUnavailable = 'allocation_unavailable';
}
