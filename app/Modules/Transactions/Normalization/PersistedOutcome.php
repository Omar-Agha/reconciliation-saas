<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Transactions\Enums\ObservationOutcome;

final readonly class PersistedOutcome
{
    /** @param list<string> $issues */
    public function __construct(
        public int $observationId,
        public ?int $transactionId,
        public ObservationOutcome $outcome,
        public array $issues,
    ) {}
}
