<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

final readonly class ReferenceProjection
{
    /** @param list<string> $distinctValues Up to two present values */
    public function __construct(private array $distinctValues, public ?int $observationId = null) {}

    public function value(): ?string
    {
        return count($this->distinctValues) === 1 ? $this->distinctValues[0] : null;
    }

    public function isAmbiguous(): bool
    {
        return count($this->distinctValues) > 1;
    }
}
