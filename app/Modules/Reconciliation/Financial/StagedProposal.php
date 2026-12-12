<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Financial;

final readonly class StagedProposal
{
    public function __construct(
        public int $left,
        public int $right,
        public string $reference,
        public string $minor,
        public string $currency,
        public int $scale,
    ) {}
}
