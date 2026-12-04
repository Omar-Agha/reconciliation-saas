<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Transactions\Enums\NormalizationFailure;
use RuntimeException;

final class NormalizationException extends RuntimeException
{
    public function __construct(public readonly NormalizationFailure $failure = NormalizationFailure::PreparedContract)
    {
        parent::__construct($failure->value);
    }
}
