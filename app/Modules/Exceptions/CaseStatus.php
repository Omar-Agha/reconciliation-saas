<?php

declare(strict_types=1);

namespace App\Modules\Exceptions;

enum CaseStatus: string
{
    case Open = 'open';
    case Investigating = 'investigating';
    case Resolved = 'resolved';
}
