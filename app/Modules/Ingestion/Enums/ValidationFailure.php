<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum ValidationFailure: string
{
    case Infrastructure = 'validation_infrastructure';
    case Limit = 'validation_limit';
    case Contract = 'validation_contract';
}
