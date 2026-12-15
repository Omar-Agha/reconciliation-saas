-- Disposable read-only diagnostic for the financial match constraint's witness checks.
-- Invoke with psql -v opened_revision=1 (or a populated deep revision).
-- Also pass -v exact_audit_key=1 to evaluate the isolated audit witness candidate.
BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY;
SET LOCAL statement_timeout = '3s';

SELECT organization_id, id AS match_id, purpose_code, opened_revision, run_id,
       left_transaction_id, right_transaction_id, actor_user_id, configuration_version_id,
       strategy_version, engine_version
FROM reconciliation_matches
WHERE opened_revision = :opened_revision
ORDER BY organization_id, id LIMIT 1
\gset

PREPARE audit_commit_proof(bigint,bigint,text,bigint,bigint,bigint,bigint,bigint,bigint,integer,integer) AS
    SELECT (SELECT count(*) FROM reconciliation_match_participants WHERE (organization_id,match_id) = ($1,$2)) <> 2
    OR NOT EXISTS (
        SELECT 1 FROM reconciliation_purposes
        WHERE (organization_id,purpose_code) = ($1,$3) AND allocation_revision >= $4
    ) OR NOT EXISTS (
        SELECT 1 FROM reconciliation_run_findings f JOIN reconciliation_runs r
            ON (r.organization_id,r.id) = (f.organization_id,f.run_id)
        WHERE (f.organization_id,f.run_id,f.transaction_id) = ($1,$5,$6)
          AND f.applied_match_id = $2 AND f.position <= r.applied_left
    ) OR NOT EXISTS (
\if :{?exact_audit_key}
        WITH witness AS MATERIALIZED (
            SELECT a.actor_user_id, a.target_type, a.metadata FROM audit_events a
            WHERE a.organization_id = $1 AND a.action = 'reconciliation.match.accepted' AND a.target_id = $2::text
        )
        SELECT 1 FROM witness a WHERE
\else
        SELECT 1 FROM audit_events a
        WHERE a.organization_id = $1 AND a.action = 'reconciliation.match.accepted' AND a.target_id = $2::text AND
\endif
          a.actor_user_id = $8
          AND a.target_type = concat_ws(chr(92),'App','Modules','Reconciliation','Models','ReconciliationMatch')
          AND a.metadata @> jsonb_build_object('run_id',$5,'purpose_code',$3,'left_transaction_id',$6,
              'right_transaction_id',$7,'allocation_revision',$4,'configuration_version_id',$9,
              'strategy_version',$10,'engine_version',$11,'outcome','accepted')
    );

SET LOCAL plan_cache_mode = force_custom_plan;
EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS)
    EXECUTE audit_commit_proof(:organization_id,:match_id,:'purpose_code',:opened_revision,:run_id,:left_transaction_id,
        :right_transaction_id,:actor_user_id,:configuration_version_id,:strategy_version,:engine_version);

SET LOCAL plan_cache_mode = force_generic_plan;
EXPLAIN (ANALYZE, BUFFERS, WAL, SETTINGS)
    EXECUTE audit_commit_proof(:organization_id,:match_id,:'purpose_code',:opened_revision,:run_id,:left_transaction_id,
        :right_transaction_id,:actor_user_id,:configuration_version_id,:strategy_version,:engine_version);

EXECUTE audit_commit_proof(:organization_id,:match_id,:'purpose_code',:opened_revision,:run_id,:left_transaction_id,
        :right_transaction_id,:actor_user_id,:configuration_version_id,:strategy_version,:engine_version);

ROLLBACK;
