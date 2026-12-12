<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

enum RequiredReferenceState: string
{
    case Valid = 'valid';
    case Ambiguous = 'ambiguous';
    case Unavailable = 'unavailable';
    case Inconsistent = 'inconsistent';
}
