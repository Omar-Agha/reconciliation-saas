<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

final readonly class NormalizedCandidate
{
    public function __construct(
        public FinancialFacts $facts,
        public ?string $trustedKey,
        public ?int $offsetSeconds,
        public ?string $reference,
        public ?string $settlementReference,
        public ?string $description,
    ) {}
}
