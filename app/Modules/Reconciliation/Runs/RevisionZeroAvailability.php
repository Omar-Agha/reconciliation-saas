<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

use App\Modules\Reconciliation\Policy\ReconciliationPurpose;

/** Phase 4.2 has no accepted claims and no authority to advance a purpose revision. */
final class RevisionZeroAvailability implements HistoricalAvailability
{
    public function claimed(int $organizationId, ReconciliationPurpose $purpose, int $revision, array $transactionIds): array
    {
        if ($revision !== 0) {
            throw new HistoricalAvailabilityUnavailable;
        }

        return [];
    }
}
