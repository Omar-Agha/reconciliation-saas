<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Enums;

enum ImportFileFormat: string
{
    case Csv = 'csv';
    case Xlsx = 'xlsx';
}
