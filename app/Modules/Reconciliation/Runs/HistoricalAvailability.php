<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use Illuminate\Container\Attributes\Bind;

#[Bind(RevisionZeroAvailability::class)]
interface HistoricalAvailability
{
    /**
     * Return the requested canonical IDs claimed for the exact organization and purpose at the captured revision.
     * An interval is active when opened_revision <= revision and closed_revision is null or revision < closed_revision.
     * Throw when the requested history cannot be resolved, even when the input page is empty.
     *
     * @param  list<int>  $transactionIds
     * @return list<int>
     *
     * @throws HistoricalAvailabilityUnavailable
     */
    public function claimed(int $organizationId, ReconciliationPurpose $purpose, int $revision, array $transactionIds): array;
}
