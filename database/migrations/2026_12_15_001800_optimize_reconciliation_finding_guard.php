<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION guard_reconciliation_finding() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                r reconciliation_runs%ROWTYPE;
                a reconciliation_run_records%ROWTYPE;
                b reconciliation_run_records%ROWTYPE;
                reciprocal reconciliation_run_findings%ROWTYPE;
                current_position integer;
                policy reconciliation_configuration_versions%ROWTYPE;
                day_delay integer;
                direction_bit integer;
                difference bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Reconciliation findings cannot be deleted' USING ERRCODE = '23514';
                END IF;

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
                SELECT * INTO STRICT r FROM reconciliation_runs
                    WHERE organization_id = NEW.organization_id AND id = NEW.run_id FOR NO KEY UPDATE;
                SELECT * INTO STRICT a FROM reconciliation_run_records
                    WHERE organization_id = NEW.organization_id AND run_id = NEW.run_id AND transaction_id = NEW.transaction_id;
                IF a.side <> NEW.side OR NEW.opposite_source_id <>
                    (CASE WHEN a.side = 'left' THEN r.right_source_id ELSE r.left_source_id END) THEN
                    RAISE EXCEPTION 'Reconciliation finding does not match the captured side' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    current_position := CASE WHEN a.side = 'left' THEN r.searched_left ELSE r.searched_right END;
                    IF r.matching_stage <> 'searching' OR NEW.outcome IS NOT NULL
                        OR NEW.position NOT BETWEEN current_position + 1 AND current_position + 64
                        OR EXISTS (
                            SELECT 1 FROM unnest(NEW.sample_ids) candidate(id)
                            LEFT JOIN financial_transactions f ON (f.organization_id, f.data_source_id, f.id) =
                                (a.organization_id, NEW.opposite_source_id, candidate.id)
                            LEFT JOIN normalization_executions e ON (e.organization_id,e.data_source_id,e.id) =
                                (f.organization_id,f.data_source_id,f.created_in_execution_id)
                            WHERE e.id IS NULL OR e.status NOT IN ('completed','completed_with_issues')
                                OR e.source_sequence > CASE WHEN a.side = 'left' THEN r.right_cutoff ELSE r.left_cutoff END
                        )
                        OR cardinality(NEW.sample_ids) <> (SELECT count(DISTINCT id) FROM unnest(NEW.sample_ids) candidate(id)) THEN
                        RAISE EXCEPTION 'Invalid structural finding' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;

                current_position := CASE WHEN a.side = 'left' THEN r.evaluated_left ELSE r.evaluated_right END;
                IF r.matching_stage <> 'evaluating' OR OLD.outcome IS NOT NULL OR NEW.outcome IS NULL
                    OR NEW.position NOT BETWEEN current_position + 1 AND current_position + 64
                    OR (a.side = 'right' AND r.evaluated_left <> r.left_count)
                    OR (to_jsonb(OLD) - ARRAY['outcome','reciprocal_incomplete','delta_minor','sole_transaction_id'])
                       IS DISTINCT FROM
                       (to_jsonb(NEW) - ARRAY['outcome','reciprocal_incomplete','delta_minor','sole_transaction_id']) THEN
                    RAISE EXCEPTION 'Invalid reconciliation finding evaluation' USING ERRCODE = '23514';
                END IF;

                IF NEW.outcome IN ('proposal','discrepancy') OR (a.side = 'right' AND OLD.sole_transaction_id IS NOT NULL) THEN
                    SELECT * INTO reciprocal FROM reconciliation_run_findings
                        WHERE organization_id = a.organization_id AND run_id = a.run_id AND transaction_id = OLD.sole_transaction_id;
                END IF;
                -- A financial left finding already requires reciprocal sole pointers. The right page
                -- can therefore check both dispositions through one keyed read, before its checkpoint.
                IF a.side = 'right'
                    AND (NEW.outcome IN ('proposal','discrepancy')
                        OR (reciprocal.outcome IN ('proposal','discrepancy') AND reciprocal.sole_transaction_id = a.transaction_id))
                    AND NEW.outcome IS DISTINCT FROM reciprocal.outcome THEN
                    RAISE EXCEPTION 'Reconciliation financial findings require both evaluated sides' USING ERRCODE = '23514';
                END IF;

                IF NEW.outcome IN ('proposal','discrepancy') THEN
                    SELECT * INTO b FROM reconciliation_run_records
                        WHERE organization_id = a.organization_id AND run_id = a.run_id AND transaction_id = reciprocal.transaction_id;
                    IF OLD.degree IS DISTINCT FROM 1 OR reciprocal.degree IS DISTINCT FROM 1
                        OR reciprocal.sole_transaction_id IS DISTINCT FROM a.transaction_id
                        OR OLD.blockers <> 0 OR reciprocal.blockers <> 0 OR b.side = a.side
                        OR a.ineligibility_mask <> 0 OR b.ineligibility_mask <> 0
                        OR NOT a.allocation_available OR NOT b.allocation_available
                        OR a.reference_value IS NULL OR a.reference_value IS DISTINCT FROM b.reference_value
                        OR a.currency_code IS DISTINCT FROM b.currency_code OR a.currency_scale IS DISTINCT FROM b.currency_scale THEN
                        RAISE EXCEPTION 'A financial finding requires reciprocal eligible reference evidence' USING ERRCODE = '23514';
                    END IF;

                    SELECT * INTO STRICT policy FROM reconciliation_configuration_versions WHERE
                        (organization_id, configuration_id, id) = (r.organization_id, r.configuration_id, r.configuration_version_id);
                    IF a.side = 'left' THEN
                        day_delay := b.civil_date - a.civil_date;
                        direction_bit := 1 << ((CASE a.direction WHEN 'credit' THEN 2 ELSE 0 END) + (CASE b.direction WHEN 'credit' THEN 1 ELSE 0 END));
                        difference := b.amount_minor - a.amount_minor;
                    ELSE
                        day_delay := a.civil_date - b.civil_date;
                        direction_bit := 1 << ((CASE b.direction WHEN 'credit' THEN 2 ELSE 0 END) + (CASE a.direction WHEN 'credit' THEN 1 ELSE 0 END));
                        difference := a.amount_minor - b.amount_minor;
                    END IF;
                    IF day_delay NOT BETWEEN 0 AND policy.max_forward_days OR (policy.direction_mask & direction_bit) = 0
                        OR (NEW.outcome = 'proposal') <> (difference = 0)
                        OR (NEW.outcome = 'discrepancy' AND a.side = 'left' AND NEW.delta_minor IS DISTINCT FROM difference) THEN
                        RAISE EXCEPTION 'Reconciliation evaluation does not satisfy the pinned financial policy' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION guard_reconciliation_finding() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                r reconciliation_runs%ROWTYPE;
                a reconciliation_run_records%ROWTYPE;
                b reconciliation_run_records%ROWTYPE;
                reciprocal reconciliation_run_findings%ROWTYPE;
                current_position integer;
                policy reconciliation_configuration_versions%ROWTYPE;
                day_delay integer;
                direction_bit integer;
                difference bigint;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Reconciliation findings cannot be deleted' USING ERRCODE = '23514';
                END IF;
                SELECT * INTO STRICT r FROM reconciliation_runs
                    WHERE organization_id = NEW.organization_id AND id = NEW.run_id FOR NO KEY UPDATE;
                SELECT * INTO STRICT a FROM reconciliation_run_records
                    WHERE organization_id = NEW.organization_id AND run_id = NEW.run_id AND transaction_id = NEW.transaction_id;
                IF a.side <> NEW.side OR NEW.opposite_source_id <>
                    (CASE WHEN a.side = 'left' THEN r.right_source_id ELSE r.left_source_id END) THEN
                    RAISE EXCEPTION 'Reconciliation finding does not match the captured side' USING ERRCODE = '23514';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    current_position := CASE WHEN a.side = 'left' THEN r.searched_left ELSE r.searched_right END;
                    IF r.matching_stage <> 'searching' OR NEW.outcome IS NOT NULL
                        OR NEW.position NOT BETWEEN current_position + 1 AND current_position + 64
                        OR EXISTS (
                            SELECT 1 FROM unnest(NEW.sample_ids) candidate(id)
                            LEFT JOIN financial_transactions f ON (f.organization_id, f.data_source_id, f.id) =
                                (a.organization_id, NEW.opposite_source_id, candidate.id)
                            LEFT JOIN normalization_executions e ON (e.organization_id,e.data_source_id,e.id) =
                                (f.organization_id,f.data_source_id,f.created_in_execution_id)
                            WHERE e.id IS NULL OR e.status NOT IN ('completed','completed_with_issues')
                                OR e.source_sequence > CASE WHEN a.side = 'left' THEN r.right_cutoff ELSE r.left_cutoff END
                        )
                        OR cardinality(NEW.sample_ids) <> (SELECT count(DISTINCT id) FROM unnest(NEW.sample_ids) candidate(id)) THEN
                        RAISE EXCEPTION 'Invalid structural finding' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END IF;

                current_position := CASE WHEN a.side = 'left' THEN r.evaluated_left ELSE r.evaluated_right END;
                IF r.matching_stage <> 'evaluating' OR OLD.outcome IS NOT NULL OR NEW.outcome IS NULL
                    OR NEW.position NOT BETWEEN current_position + 1 AND current_position + 64
                    OR (a.side = 'right' AND r.evaluated_left <> r.left_count)
                    OR (to_jsonb(OLD) - ARRAY['outcome','reciprocal_incomplete','delta_minor','sole_transaction_id'])
                       IS DISTINCT FROM
                       (to_jsonb(NEW) - ARRAY['outcome','reciprocal_incomplete','delta_minor','sole_transaction_id']) THEN
                    RAISE EXCEPTION 'Invalid reconciliation finding evaluation' USING ERRCODE = '23514';
                END IF;

                IF NEW.outcome IN ('proposal','discrepancy') OR (a.side = 'right' AND OLD.sole_transaction_id IS NOT NULL) THEN
                    SELECT * INTO reciprocal FROM reconciliation_run_findings
                        WHERE organization_id = a.organization_id AND run_id = a.run_id AND transaction_id = OLD.sole_transaction_id;
                END IF;
                -- A financial left finding already requires reciprocal sole pointers. The right page
                -- can therefore check both dispositions through one keyed read, before its checkpoint.
                IF a.side = 'right'
                    AND (NEW.outcome IN ('proposal','discrepancy')
                        OR (reciprocal.outcome IN ('proposal','discrepancy') AND reciprocal.sole_transaction_id = a.transaction_id))
                    AND NEW.outcome IS DISTINCT FROM reciprocal.outcome THEN
                    RAISE EXCEPTION 'Reconciliation financial findings require both evaluated sides' USING ERRCODE = '23514';
                END IF;

                IF NEW.outcome IN ('proposal','discrepancy') THEN
                    SELECT * INTO b FROM reconciliation_run_records
                        WHERE organization_id = a.organization_id AND run_id = a.run_id AND transaction_id = reciprocal.transaction_id;
                    IF OLD.degree IS DISTINCT FROM 1 OR reciprocal.degree IS DISTINCT FROM 1
                        OR reciprocal.sole_transaction_id IS DISTINCT FROM a.transaction_id
                        OR OLD.blockers <> 0 OR reciprocal.blockers <> 0 OR b.side = a.side
                        OR a.ineligibility_mask <> 0 OR b.ineligibility_mask <> 0
                        OR NOT a.allocation_available OR NOT b.allocation_available
                        OR a.reference_value IS NULL OR a.reference_value IS DISTINCT FROM b.reference_value
                        OR a.currency_code IS DISTINCT FROM b.currency_code OR a.currency_scale IS DISTINCT FROM b.currency_scale THEN
                        RAISE EXCEPTION 'A financial finding requires reciprocal eligible reference evidence' USING ERRCODE = '23514';
                    END IF;

                    SELECT * INTO STRICT policy FROM reconciliation_configuration_versions WHERE
                        (organization_id, configuration_id, id) = (r.organization_id, r.configuration_id, r.configuration_version_id);
                    IF a.side = 'left' THEN
                        day_delay := b.civil_date - a.civil_date;
                        direction_bit := 1 << ((CASE a.direction WHEN 'credit' THEN 2 ELSE 0 END) + (CASE b.direction WHEN 'credit' THEN 1 ELSE 0 END));
                        difference := b.amount_minor - a.amount_minor;
                    ELSE
                        day_delay := a.civil_date - b.civil_date;
                        direction_bit := 1 << ((CASE b.direction WHEN 'credit' THEN 2 ELSE 0 END) + (CASE a.direction WHEN 'credit' THEN 1 ELSE 0 END));
                        difference := a.amount_minor - b.amount_minor;
                    END IF;
                    IF day_delay NOT BETWEEN 0 AND policy.max_forward_days OR (policy.direction_mask & direction_bit) = 0
                        OR (NEW.outcome = 'proposal') <> (difference = 0)
                        OR (NEW.outcome = 'discrepancy' AND a.side = 'left' AND NEW.delta_minor IS DISTINCT FROM difference) THEN
                        RAISE EXCEPTION 'Reconciliation evaluation does not satisfy the pinned financial policy' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);
    }
};
