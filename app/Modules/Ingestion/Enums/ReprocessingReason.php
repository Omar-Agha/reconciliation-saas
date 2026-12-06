<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum ReprocessingReason: string
{
    case EmptyRowPolicy = 'empty_row_policy';
}
