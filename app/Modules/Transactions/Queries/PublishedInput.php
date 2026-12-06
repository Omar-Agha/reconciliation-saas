<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Modules\Transactions\Enums\EligibilityReason;
use App\Modules\Transactions\Enums\TransactionDirection;
use App\Modules\Transactions\Money\Money;

/** @internal Exact published facts and permitted evidence pointers as of a captured boundary. */
final readonly class PublishedInput
{
    /** @param list<EligibilityReason> $ineligibility */
    public function __construct(
        public int $transactionId,
        public int $sourceId,
        public string $civilDate,
        public Money $amount,
        public ?TransactionDirection $direction,
        public ReferenceProjection $reference,
        public ?PublishedEvidenceValue $instant,
        public bool $instantAmbiguous,
        public int $creationSequence,
        public int $creationExecutionId,
        public int $originObservationId,
        public array $ineligibility,
    ) {}
}
