<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Queries;

use App\Modules\Reconciliation\Financial\ApplyDisposition;
use App\Modules\Reconciliation\Matching\FindingOutcome;

final readonly class FinancialOutcome
{
    /** @param array<string,mixed>|null $checkedEvidence */
    public function __construct(
        public int $transactionId,
        public int $position,
        public FindingOutcome $stagedOutcome,
        public ?ApplyDisposition $disposition,
        public ?int $matchId,
        public ?array $checkedEvidence,
        public ?string $deltaMinor,
        public ?int $checkedRevision,
        public ?int $leftCheckedCutoff,
        public ?int $rightCheckedCutoff,
    ) {}
}
