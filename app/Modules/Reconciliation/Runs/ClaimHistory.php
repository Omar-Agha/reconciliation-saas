<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Runs;

use App\Modules\Reconciliation\Policy\ReconciliationPurpose;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Historical reads use the admitted purpose revision. Current reads require the caller's purpose lock. */
final class ClaimHistory implements HistoricalAvailability
{
    public function claimed(int $organizationId, ReconciliationPurpose $purpose, int $revision, array $transactionIds): array
    {
        try {
            $row = DB::selectOne(<<<'SQL'
                SELECT to_json(ARRAY(
                    SELECT DISTINCT c.transaction_id
                    FROM jsonb_array_elements_text(?::jsonb) requested(id)
                    CROSS JOIN LATERAL (
                        SELECT p.transaction_id FROM reconciliation_match_participants p
                        WHERE (p.organization_id,p.purpose_code,p.transaction_id) = (s.organization_id,s.purpose_code,requested.id::bigint)
                          AND p.opened_revision <= ? AND (p.closed_revision IS NULL OR p.closed_revision > ?)
                        OFFSET 0
                    ) c ORDER BY c.transaction_id
                )) AS claimed
                FROM reconciliation_purposes s
                WHERE (s.organization_id,s.purpose_code) = (?,?) AND ? BETWEEN 0 AND s.allocation_revision
                AND (? = 0 OR EXISTS (SELECT 1 FROM reconciliation_matches m
                    WHERE (m.organization_id,m.purpose_code,m.opened_revision) = (s.organization_id,s.purpose_code,?)))
                SQL, [json_encode($transactionIds, JSON_THROW_ON_ERROR), $revision, $revision,
                $organizationId, $purpose->value, $revision, $revision, $revision]);
        } catch (QueryException $failure) {
            if (! in_array($failure->errorInfo[0] ?? null, ['42P01', '42703'], true)) {
                throw $failure;
            }
            throw new HistoricalAvailabilityUnavailable;
        }
        if ($row === null) {
            throw new HistoricalAvailabilityUnavailable;
        }

        return json_decode($row->claimed, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param list<int> $transactionIds @return array<int,int> canonical ID to active match ID */
    public function activeMatches(int $organizationId, ReconciliationPurpose $purpose, array $transactionIds): array
    {
        return DB::table('reconciliation_match_participants')
            ->where('organization_id', $organizationId)->where('purpose_code', $purpose->value)->whereNull('closed_revision')
            ->whereIntegerInRaw('transaction_id', $transactionIds)->pluck('match_id', 'transaction_id')->all();
    }
}
