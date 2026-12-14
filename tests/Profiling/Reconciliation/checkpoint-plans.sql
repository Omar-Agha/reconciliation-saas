-- Run with psql -v organization=... -v run=... -v position=... on the disposable catalog.
BEGIN READ ONLY;
SET LOCAL statement_timeout = '3s';

SELECT transaction_id AS canonical
FROM reconciliation_run_findings
WHERE (organization_id,run_id,side,position)=(:organization,:run,'left',:position)
\gset

PREPARE audit_finding (bigint,bigint,bigint) AS
    SELECT * FROM reconciliation_run_findings
    WHERE (organization_id,run_id,transaction_id)=($1,$2,$3);

PREPARE audit_apply_prefix (bigint,bigint,integer,integer) AS
    SELECT count(*) FILTER (WHERE outcome = 'proposal'),
           count(*) FILTER (WHERE apply_disposition IS NOT NULL),
           count(*) FILTER (WHERE apply_disposition = 'accepted')
    FROM reconciliation_run_findings
    WHERE (organization_id,run_id,side)=($1,$2,'left') AND position > $3 AND position <= $4;

SELECT :position - 32 AS preceding \gset

SET LOCAL plan_cache_mode = force_custom_plan;
EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS)
    EXECUTE audit_finding(:organization,:run,:canonical);
EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS)
    EXECUTE audit_apply_prefix(:organization,:run,:preceding,:position);

SET LOCAL plan_cache_mode = force_generic_plan;
EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS)
    EXECUTE audit_finding(:organization,:run,:canonical);
EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS)
    EXECUTE audit_apply_prefix(:organization,:run,:preceding,:position);

ROLLBACK;
