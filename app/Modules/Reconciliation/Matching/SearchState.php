<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Matching;

enum SearchState: string
{
    case Complete = 'complete';
    case Overflow = 'overflow';
    case EvidenceLimited = 'evidence_limited';
    case AmbiguousReference = 'ambiguous_reference';
}
