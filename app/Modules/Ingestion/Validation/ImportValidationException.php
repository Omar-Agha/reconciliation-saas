<?php

declare(strict_types=1);

namespace App\Modules\Ingestion\Validation;

use App\Modules\Ingestion\Enums\ValidationFailure;
use RuntimeException;

final class ImportValidationException extends RuntimeException
{
    public function __construct(public readonly ValidationFailure $failure)
    {
        parent::__construct($failure->value);
    }
}
