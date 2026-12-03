<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ImportFileFormat;

class SourceParsers
{
    public function forFormat(ImportFileFormat $format): SourceParser
    {
        return match ($format) {
            ImportFileFormat::Csv => new CsvParser,
            ImportFileFormat::Xlsx => new XlsxParser,
        };
    }
}
