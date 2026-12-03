<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum ValidationStatus: string
{
    case Pending = 'pending';
    case Passed = 'passed';
    case Invalid = 'invalid';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
