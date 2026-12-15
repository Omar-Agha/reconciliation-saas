<?php

declare(strict_types=1);

/** Experimental replacement for the reciprocal lookup only. Also accepts the captured client SQL. */
function exactReciprocalLookup(string $source, string $variant = 'join'): string
{
    $from = <<<'SQL'
        JOIN LATERAL (
            SELECT f.outcome,f.search_state,f.degree,f.blockers,f.sample_ids FROM reconciliation_run_findings f
            WHERE (f.organization_id,f.run_id,f.transaction_id) = (page.organization_id,page.run_id,ids.id) OFFSET 0
        ) f ON true
        SQL;
    $exactJoin = <<<'SQL'
        JOIN reconciliation_run_findings f
            ON (f.organization_id,f.run_id,f.transaction_id) = (page.organization_id,page.run_id,ids.id)
        SQL;
    if ($variant === 'join') {
        return replaceReciprocalFragment($source, $from, $exactJoin);
    }
    if ($variant !== 'batch') {
        throw new InvalidArgumentException('Expected the join or batch variant.');
    }

    $source = replaceReciprocalFragment($source, $from, 'JOIN proofs f ON f.transaction_id = ids.id');
    $select = <<<'SQL'
        )
        SELECT page.position, f.outcome, i.*, e.catalog_version, f.search_state, f.degree, f.blockers,
        SQL;
    $withProofs = <<<'SQL'
        ), proofs AS MATERIALIZED (
            SELECT f.transaction_id, f.outcome, f.search_state, f.degree, f.blockers, f.sample_ids
            FROM reconciliation_run_findings f
            WHERE (f.organization_id,f.run_id) = (SELECT p.organization_id,p.run_id FROM page p LIMIT 1)
              AND f.transaction_id = ANY (ARRAY(
                  SELECT ids.id FROM page p CROSS JOIN LATERAL (VALUES (p.anchor), (p.counterpart)) ids(id)
              ))
        )
        SELECT page.position, f.outcome, i.*, e.catalog_version, f.search_state, f.degree, f.blockers,
        SQL;

    return replaceReciprocalFragment($source, $select, $withProofs);
}

function replaceReciprocalFragment(string $source, string $from, string $to): string
{
    // Both the PHP source and the captured nowdoc use the same relative indentation.
    $pattern = '/^( *)'.str_replace("\n", '\\R\\1', preg_quote($from, '/')).'/m';
    $replacement = preg_replace_callback($pattern, static function (array $match) use ($to): string {
        return $match[1].str_replace("\n", "\n".$match[1], $to);
    }, $source, count: $count);
    if ($replacement === null || $count !== 1) {
        throw new RuntimeException('Expected exactly one baseline reciprocal finding lookup.');
    }

    return $replacement;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    echo exactReciprocalLookup(stream_get_contents(STDIN), $argv[1] ?? 'join');
}
