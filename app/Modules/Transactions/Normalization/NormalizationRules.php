<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

use App\Modules\Transactions\Enums\TransactionIdentityMode;

interface NormalizationRules
{
    public function normalize(PreparedRow $row, TransactionIdentityMode $identityMode, int $catalogEdition): NormalizedCandidate|RowRejection;

    /** @return list<string> */
    public function differences(FinancialFacts $canonicalWithHistory, FinancialFacts $candidate): array;
}
