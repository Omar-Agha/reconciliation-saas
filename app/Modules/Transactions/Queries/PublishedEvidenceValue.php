<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Money\Money;

final readonly class PublishedEvidenceValue
{
    public function __construct(public int $observationId, public string|Money $value, public ?int $offsetSeconds = null) {}
}
