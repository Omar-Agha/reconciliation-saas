<?php

declare(strict_types=1);

namespace App\Modules\Transactions\Queries;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * @internal Historical membership of exact requested references. Only canonical IDs leave Transactions.
 *
 * @phpstan-type Probe array{endpoint:int,reference:string,currency:string,scale:int,from:string,through:string,directions:list<string>}
 * @phpstan-type Result array{ids:list<int>,evidenceLimited:bool}
 */
final readonly class HistoricalReferenceCandidates
{
    public const int EVIDENCE_BUDGET = 256;

    public const int SENTINEL = 9;

    public function __construct(private CustomerTransactionAccess $access) {}

    /**
     * @param  list<Probe>  $probes
     * @return array<int, Result>
     */
    public function search(User $actor, PublishedInputBoundary $boundary, int $sourceId, array $probes): array
    {
        $organization = $this->access->member($actor)->organization_id;
        if ($boundary->organizationId !== $organization || ! isset($boundary->sourceSequences[$sourceId])) {
            throw new AuthorizationException;
        }
        if (count($probes) > 64) {
            throw new InvalidArgumentException('Too many historical reference probes.');
        }
        if ($probes === []) {
            return [];
        }

        // Bound inspected evidence after structural and publication predicates, then deduplicate canonicals.
        // ORDER BY immutable observation ID keeps the inspected subset stable at the pinned cutoff.
        try {
            $rows = DB::select(<<<'SQL'
                WITH scope AS (SELECT ?::bigint AS organization_id, ?::bigint AS source_id, ?::bigint AS cutoff)
                SELECT p.endpoint, hit.evidence_count, hit.candidates
                FROM scope
                CROSS JOIN jsonb_to_recordset(?::jsonb) AS p(endpoint bigint, reference text, currency text,
                    scale smallint, "from" date, through date, directions jsonb)
                CROSS JOIN LATERAL (
                    WITH evidence AS MATERIALIZED (
                        SELECT o.financial_transaction_id
                        FROM transaction_observations o
                        CROSS JOIN LATERAL (
                            SELECT f.created_in_execution_id FROM financial_transactions f
                            WHERE (f.organization_id, f.data_source_id, f.id) =
                                  (o.organization_id, o.data_source_id, o.financial_transaction_id)
                              AND f.currency_code = p.currency COLLATE "C" AND f.currency_scale = p.scale
                              AND jsonb_exists(p.directions, f.direction)
                              AND f.transaction_date BETWEEN p."from" AND p.through
                            OFFSET 0
                        ) f
                        JOIN normalization_executions observed
                            ON (observed.organization_id, observed.data_source_id, observed.id) =
                               (o.organization_id, o.data_source_id, o.normalization_execution_id)
                        JOIN normalization_executions created
                            ON (created.organization_id, created.data_source_id, created.id) =
                               (o.organization_id, o.data_source_id, f.created_in_execution_id)
                        WHERE o.organization_id = scope.organization_id AND o.data_source_id = scope.source_id
                          AND o.outcome IN ('materialized', 'observed') AND o.reference IS NOT NULL
                          AND o.reference = p.reference COLLATE "C"
                          AND observed.status IN ('completed', 'completed_with_issues') AND observed.source_sequence <= scope.cutoff
                          AND created.status IN ('completed', 'completed_with_issues') AND created.source_sequence <= scope.cutoff
                        ORDER BY o.id LIMIT ?
                    )
                    SELECT (SELECT count(*) FROM evidence) AS evidence_count,
                        (SELECT coalesce(json_agg(ids.financial_transaction_id ORDER BY ids.financial_transaction_id), '[]'::json)
                         FROM (SELECT DISTINCT financial_transaction_id FROM evidence
                               ORDER BY financial_transaction_id LIMIT ?) ids) AS candidates
                ) hit
                SQL, [
                $organization, $sourceId, $boundary->sourceSequences[$sourceId],
                json_encode($probes, JSON_THROW_ON_ERROR), self::EVIDENCE_BUDGET + 1, self::SENTINEL,
            ]);
        } catch (QueryException) {
            // Search failure is retryable from the unchanged checkpoint. Omit reference bindings from the error.
            throw new RuntimeException('Historical reference competition could not be completed.');
        }

        $results = [];
        foreach ($rows as $row) {
            $results[$row->endpoint] = [
                'ids' => json_decode($row->candidates, true, flags: JSON_THROW_ON_ERROR),
                'evidenceLimited' => $row->evidence_count > self::EVIDENCE_BUDGET,
            ];
        }

        return $results;
    }
}
