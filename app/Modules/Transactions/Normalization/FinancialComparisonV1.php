<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Normalization;

final class FinancialComparisonV1
{
    /** @return list<string> */
    public function differences(FinancialFacts $established, FinancialFacts $candidate): array
    {
        $currencyDiffers = $established->magnitude->currencyCode() !== $candidate->magnitude->currencyCode();
        $scaleDiffers = $established->magnitude->scale() !== $candidate->magnitude->scale();
        $sameUnit = ! $currencyDiffers && ! $scaleDiffers;

        $compareDirection = ! $established->magnitude->isZero() || ! $candidate->magnitude->isZero()
            || ($established->direction !== null && $candidate->direction !== null);

        $differences = [
            'currency_mismatch' => $currencyDiffers,
            'scale_mismatch' => $scaleDiffers,
            'primary_amount_mismatch' => $sameUnit && ! $established->magnitude->equals($candidate->magnitude),
            'direction_mismatch' => $compareDirection && $established->direction !== $candidate->direction,
            'date_mismatch' => $established->civilDate !== $candidate->civilDate,
            'instant_mismatch' => $established->instant !== null && $candidate->instant !== null && $established->instant !== $candidate->instant,
        ];

        foreach (['gross', 'fee', 'net'] as $field) {
            $previous = $established->components[$field] ?? null;
            $next = $candidate->components[$field] ?? null;
            $differences[$field.'_mismatch'] = $sameUnit && $previous !== null && $next !== null && ! $previous->equals($next);
        }

        return array_keys(array_filter($differences));
    }
}
