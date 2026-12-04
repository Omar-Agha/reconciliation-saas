<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Enums;

enum TransactionIdentityMode: string
{
    case RowOnly = 'row_only';
    case StableExternal = 'stable_external';
}
