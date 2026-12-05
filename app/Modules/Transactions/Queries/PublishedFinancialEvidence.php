<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\EligibilityReason;

final readonly class PublishedFinancialEvidence
{
    /**
     * @param  array<'gross'|'fee'|'net', PublishedEvidenceValue>  $components
     * @param  list<EligibilityReason>  $ineligibility
     */
    public function __construct(
        public int $transactionId,
        public ReferenceProjection $reference,
        public ReferenceProjection $settlementReference,
        public ?PublishedEvidenceValue $description,
        public ?PublishedEvidenceValue $instant,
        public bool $instantAmbiguous,
        public array $components,
        public array $ineligibility,
        public bool $offsetAmbiguous = false,
    ) {}

    public function isEligible(): bool
    {
        return $this->ineligibility === [];
    }
}
