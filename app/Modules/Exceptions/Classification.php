<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

enum Classification: string
{
    case MissingInformation = 'missing_information';
    case Competition = 'competition';
    case AmountDifference = 'amount_difference';
    case SourceIdentity = 'source_identity';
    case AllocationConflict = 'allocation_conflict';
    case IncorrectMatch = 'incorrect_match';
    case Other = 'other';
}
