-- Disposable Phase 4.7.2A diagnostic. This file is outside the migration runner.
DO $prototype$
DECLARE
    old_definition text;
    original constant text := $original$    SELECT * INTO STRICT r FROM reconciliation_runs
        WHERE organization_id = NEW.organization_id AND id = NEW.run_id FOR NO KEY UPDATE;$original$;
    fast_lookup constant text := $fast$
    -- Keep BEFORE ROW enforcement for attempted inserts, including ON CONFLICT.
    -- On any miss, use the original ordered checks and their exact error behavior.
    IF TG_OP = 'INSERT' AND cardinality(NEW.sample_ids) IN (0, 1) THEN
        PERFORM 1
        FROM (
            SELECT organization_id, id, matching_stage, searched_left, searched_right,
                   left_source_id, right_source_id, left_cutoff, right_cutoff
            FROM reconciliation_runs
            WHERE (organization_id,id) = (NEW.organization_id,NEW.run_id)
            FOR NO KEY UPDATE
        ) locked
        JOIN reconciliation_run_records captured
          ON (captured.organization_id,captured.run_id,captured.transaction_id) =
             (locked.organization_id,locked.id,NEW.transaction_id)
        WHERE captured.side = NEW.side
          AND NEW.opposite_source_id = CASE captured.side WHEN 'left' THEN locked.right_source_id ELSE locked.left_source_id END
          AND locked.matching_stage = 'searching' AND NEW.outcome IS NULL
          AND NEW.position > CASE captured.side WHEN 'left' THEN locked.searched_left ELSE locked.searched_right END
          AND NEW.position <= CASE captured.side WHEN 'left' THEN locked.searched_left ELSE locked.searched_right END + 64
          AND (cardinality(NEW.sample_ids) = 0 OR EXISTS (
              SELECT 1
              FROM financial_transactions f JOIN normalization_executions e
                ON (e.organization_id,e.data_source_id,e.id) =
                   (f.organization_id,f.data_source_id,f.created_in_execution_id)
              WHERE (f.organization_id,f.data_source_id,f.id) =
                    (captured.organization_id,NEW.opposite_source_id,(SELECT unnest(NEW.sample_ids)))
                AND e.status IN ('completed','completed_with_issues')
                AND e.source_sequence <= CASE captured.side WHEN 'left' THEN locked.right_cutoff ELSE locked.left_cutoff END
          ));
        IF FOUND THEN
            RETURN NEW;
        END IF;
    END IF;
$fast$;
BEGIN
    IF current_user <> 'audit471'
        OR current_database() NOT IN ('reconciliation_audit471','reconciliation_audit471_small','reconciliation_test') THEN
        RAISE EXCEPTION 'The finding prototype requires the disposable audit server';
    END IF;

    old_definition := pg_get_functiondef('guard_reconciliation_finding()'::regprocedure);
    IF strpos(old_definition, '-- Keep BEFORE ROW enforcement') <> 0 THEN
        RETURN;
    END IF;
    IF (length(old_definition) - length(replace(old_definition, original, ''))) <> length(original) THEN
        RAISE EXCEPTION 'Unexpected production finding guard definition';
    END IF;
    EXECUTE replace(old_definition, original, fast_lookup || original);
END
$prototype$;
