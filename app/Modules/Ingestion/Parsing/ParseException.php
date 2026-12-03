<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Parsing;

use App\Modules\Ingestion\Enums\ParsingFailure;
use RuntimeException;

final class ParseException extends RuntimeException
{
    public function __construct(public readonly ParsingFailure $failure)
    {
        parent::__construct($failure->message());
    }
}
