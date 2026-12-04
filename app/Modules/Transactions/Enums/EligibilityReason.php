<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Enums;

enum EligibilityReason: string
{
    case PublishedConflict = 'published_conflict';
    case PublishedTrustedKeyRejection = 'published_trusted_key_rejection';
    case ZeroAmount = 'zero_amount';
    case RowIdentity = 'row_identity';
}
